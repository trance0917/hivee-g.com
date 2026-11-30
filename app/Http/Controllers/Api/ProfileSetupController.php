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
        $data = $request->validate([
            'name' => DisplayName::rules(),
            'text_id' => self::TEXT_ID_RULES,
        ], DisplayName::messages() + self::TEXT_ID_MESSAGES);
        $textId = strtolower($data['text_id']);

        try {
            DB::transaction(function () use ($request, $data, $textId): void {
                $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
                // 再送や別タブからの保存では、先に確定した名前と公開IDを保持する。
                if (! $user->requiresProfileSetup()) {
                    return;
                }

                if ($this->textIdExists($textId)) {
                    throw ValidationException::withMessages(['text_id' => self::TEXT_ID_TAKEN]);
                }

                $user->name = $data['name'];
                $user->text_id = $textId;
                $user->save();
            });
        } catch (UniqueConstraintViolationException) {
            // 別のアカウントが同じIDを先に保存した場合も、DBのユニーク制約で競合を防ぐ。
            throw ValidationException::withMessages(['text_id' => self::TEXT_ID_TAKEN]);
        }

        return $initialData($request);
    }

    private function textIdExists(string $textId): bool
    {
        // ソフトデリート済みのIDもDBのユニーク制約に含まれる。
        return User::withTrashed()->matchingTextId($textId)->exists();
    }
}
