<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\DisplayName;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Exceptions\DecoderException;

final class WorldSettingsController extends Controller
{
    public function fairyAvatar(Request $request, int $character, InitialDataController $initialData): JsonResponse
    {
        // 他人の妖精や系統選択待ちの枠は、画像の処理やファイル作成に進む前に除外する。
        $owner = $request->user();
        abort_unless($owner->characters()->whereKey($character)->exists(), 404);
        $image = null;
        if ($request->isMethod('post')) {
            $data = $request->validate([
                'avatar' => ['bail', 'required', 'file', 'max:1024', 'mimetypes:image/png', 'dimensions:width=256,height=256'],
            ], ['avatar.*' => '画像は256×256px、1MB以内のPNGを指定してください。']);
            $image = $data['avatar']->get();
            // アップロード済みのファイルを読み出せなかった場合も、既定画像に戻すのはDELETEだけ。
            if (! is_string($image) || $image === '') {
                throw ValidationException::withMessages(['avatar' => '画像を読み込めませんでした。もう一度お試しください。']);
            }
        }
        try {
            UserService::replaceAvatar($owner->id, $image, $character);
        } catch (DecoderException) {
            // ヘッダーのみ正しく、中身の壊れたPNGを既定画像へのリセットとみなさない。
            throw ValidationException::withMessages(['avatar' => '画像を読み込めませんでした。別の画像を選択してください。']);
        }

        return $initialData($request);
    }

    public function fairies(Request $request, InitialDataController $initialData): JsonResponse
    {
        $messages = [];
        foreach (DisplayName::messages() as $key => $value) {
            $messages['fairies.*.'.$key] = $value;
        }
        $changes = $request->validate([
            'fairies' => ['required', 'array', 'list', 'max:100'],
            'fairies.*.id' => ['required', 'integer', 'distinct'],
            'fairies.*.name' => DisplayName::rules(),
        ], $messages)['fairies'];

        DB::transaction(function () use ($request, $changes) {
            $fairies = $request->user()->characters()->whereNotNull('specialty')
                ->whereKey(array_column($changes, 'id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($fairies->count() === count($changes), 422, '名前を変更できる妖精を選んでください。');
            foreach ($changes as $change) {
                $fairies[$change['id']]->update(['name' => $change['name']]);
            }
        }, 3);

        return $initialData($request);
    }

    public function notifications(Request $request): JsonResponse
    {
        return $this->preferencesResponse($request->user()->fresh());
    }

    public function updateNotifications(Request $request): JsonResponse
    {
        $rules = array_fill_keys(array_keys(User::NOTICE_DEFAULTS), ['sometimes', 'boolean']);
        $changes = $request->validate($rules);
        abort_if($changes === [], 422, '変更する設定を指定してください。');

        $user = DB::transaction(function () use ($request, $changes) {
            $user = User::lockForUpdate()->findOrFail($request->user()->id);
            if (($changes['email_enabled'] ?? false) && ! $user->canReceiveWorldMail()) {
                throw ValidationException::withMessages(['email' => '確認済みのメールアドレスが必要です。']);
            }
            $user->notification_preferences = array_replace($user->noticePreferences(), array_map('boolval', $changes));
            $user->save();
            return $user;
        }, 3);

        return $this->preferencesResponse($user);
    }

    private function preferencesResponse(User $user): JsonResponse
    {
        return response()->json(['preferences' => $user->noticePreferences(), 'email_available' => $user->canReceiveWorldMail()]);
    }
}
