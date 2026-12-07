<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\DisplayName;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProfileSetupController extends Controller
{
    private const TEXT_ID_RULES = ['bail', 'required', 'string', 'regex:/\A[A-Za-z0-9_-]{3,16}\z/'];
    private const TEXT_ID_MESSAGES = [
        'text_id.required' => '公開IDを入力してください。',
        'text_id.regex' => '公開IDは半角英数字・ハイフン・アンダースコアで3〜16文字にしてください。',
    ];
    private const TEXT_ID_TAKEN = 'この公開IDはすでに使われています。';

    public function checkTextId(Request $request): JsonResponse
    {
        abort_unless($request->user()->requiresProfileSetup(), 409, 'プロフィールは設定済みです。');
        $data = $request->validate(['text_id' => self::TEXT_ID_RULES], self::TEXT_ID_MESSAGES);

        return response()->json([
            'available' => ! $this->textIdExists(strtolower($data['text_id'])),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, InitialDataController $initialData): JsonResponse
    {
        return $this->saveProfile($request, $initialData, true);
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
            'text_id' => [...$presence, ...self::TEXT_ID_RULES],
        ], DisplayName::messages() + self::TEXT_ID_MESSAGES);
        abort_if($data === [], 422, '変更する項目を指定してください。');
        $textId = isset($data['text_id']) ? strtolower($data['text_id']) : null;

        try {
            DB::transaction(function () use ($request, $data, $textId, $initialOnly): void {
                $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
                // 再送や別タブからの保存では、先に確定した名前と公開IDを保持する。
                if ($initialOnly && ! $user->requiresProfileSetup()) {
                    return;
                }

                if ($textId !== null && $this->textIdExists($textId, $user->id)) {
                    throw ValidationException::withMessages(['text_id' => self::TEXT_ID_TAKEN]);
                }

                $user->name = $data['name'] ?? $user->name;
                $user->text_id = $textId ?? $user->text_id;
                $user->save();
            });
        } catch (UniqueConstraintViolationException) {
            // 別のアカウントが同じIDを先に保存した場合も、DBのユニーク制約で競合を防ぐ。
            throw ValidationException::withMessages(['text_id' => self::TEXT_ID_TAKEN]);
        }

        return $initialData($request);
    }

    private function textIdExists(string $textId, ?int $except = null): bool
    {
        // ソフトデリート済みのIDもDBのユニーク制約に含まれる。
        return User::withTrashed()->matchingTextId($textId)
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))->exists();
    }
}
