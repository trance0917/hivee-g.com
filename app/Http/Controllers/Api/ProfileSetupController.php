<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\DisplayName;
use App\Rules\PublicUserId;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProfileSetupController extends Controller
{
    // 管理画面で作ったユーザーの公開IDも含めて空きを判定する。
    public function checkTextId(Request $request): JsonResponse
    {
        abort_unless($request->user()->requiresProfileSetup(), 409, 'プロフィールは設定済みです。');
        $data = $request->validate(['text_id' => PublicUserId::RULES], PublicUserId::MESSAGES);

        return response()->json([
            'available' => ! PublicUserId::exists(strtolower($data['text_id'])),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, InitialDataController $initialData): JsonResponse
    {
        return $this->saveProfile($request, $initialData, true);
    }

    public function avatar(Request $request, InitialDataController $initialData): JsonResponse
    {
        $image = null;
        if ($request->isMethod('post')) {
            $request->validate(['avatar' => ['bail', 'required', 'file', 'max:1024', 'mimetypes:image/png', 'dimensions:width=256,height=256']]);
            $image = $request->file('avatar')->get();
        }
        \App\Services\UserService::replaceAvatar($request->user()->id, $image);
        return $initialData($request);
    }

    public function update(Request $request, InitialDataController $initialData): JsonResponse
    {
        return $this->saveProfile($request, $initialData, false);
    }

    private function saveProfile(Request $request, InitialDataController $initialData, bool $initialOnly): JsonResponse
    {
        $presence = $initialOnly ? [] : ['sometimes'];
        $data = $request->validate([
            'name' => [...$presence, ...DisplayName::rules()],
            'text_id' => [...$presence, ...PublicUserId::RULES],
            'bio' => $initialOnly ? ['exclude'] : ['sometimes', 'nullable', 'string', 'max:150'],
        ], DisplayName::messages() + PublicUserId::MESSAGES + [
            'bio.string' => '自己紹介は文字で入力してください。',
            'bio.max' => '自己紹介は150文字以内で入力してください。',
        ]);
        abort_if($data === [], 422, '変更する項目を指定してください。');
        $textId = isset($data['text_id']) ? strtolower($data['text_id']) : null;

        try {
            DB::transaction(function () use ($request, $data, $textId, $initialOnly): void {
                $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
                // 再送や別タブからの保存では、先に確定した名前と公開IDを保持する。
                if ($initialOnly && ! $user->requiresProfileSetup()) {
                    return;
                }

                $now = now();
                $errors = [];
                if (! $initialOnly) {
                    foreach (User::PROFILE_CHANGE_DAYS as $field => $days) {
                        $value = $field === 'text_id' ? $textId : ($data['name'] ?? null);
                        $current = $field === 'text_id' ? strtolower((string) $user->text_id) : $user->name;
                        if ($value === null || $value === $current) {
                            continue;
                        }
                        $available = $user->nextProfileChangeAt($field);
                        if ($available && $now->lt($available)) {
                            $date = $available->copy()->setTimezone('Asia/Tokyo')->format('Y/m/d H:i:s');
                            $errors[$field] = "次の変更は{$date}（日本時間）から可能です。";
                        } else {
                            $user->setAttribute($field.'_changed_at', $now);
                        }
                    }
                }
                if ($errors) {
                    throw ValidationException::withMessages($errors);
                }
                if ($textId !== null && PublicUserId::exists($textId, $user->id)) {
                    throw ValidationException::withMessages(['text_id' => PublicUserId::TAKEN]);
                }

                $user->name = $data['name'] ?? $user->name;
                // 名前・IDの変更期限とは独立。未送信なら保持し、空欄を保存した場合のみ消す。
                if (array_key_exists('bio', $data)) {
                    $user->bio = $data['bio'];
                }
                if ($textId !== null && ($initialOnly || strtolower((string) $user->text_id) !== $textId)) {
                    $user->text_id = $textId;
                }
                $user->save();
            });
        } catch (UniqueConstraintViolationException) {
            // 別のアカウントが同じIDを先に保存した場合も、DBのユニーク制約で競合を防ぐ。
            throw ValidationException::withMessages(['text_id' => PublicUserId::TAKEN]);
        }

        return $initialData($request);
    }
}
