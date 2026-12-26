<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Models\Village;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 村長の案内文だけを変更する。募集の停止や入村条件の設定は行わない。 */
final class VillageRecruitmentController
{
    public function __invoke(Request $request, Village $village): JsonResponse
    {
        $input = $request->validate([
            // 空欄は削除。改行と絵文字は許し、表示を乱す制御文字や方向指定は受け付けない。
            'message' => ['bail', 'present', 'nullable', 'string', 'max:100', 'not_regex:/[\x00-\x09\x0B-\x1F\x7F-\x9F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u'],
            'previous_message' => ['present', 'nullable', 'string', 'max:100'],
        ], [
            'message.max' => '募集メッセージは100文字以内で入力してください。',
            'message.not_regex' => '募集メッセージに使用できない文字が含まれています。',
        ]);

        $details = DB::transaction(function () use ($request, $village, $input): array {
            // 移籍・村長交代と同じ順にロックし、画面を開いた後に権限が変わっても更新させない。
            $actor = User::lockForUpdate()->findOrFail($request->user()->id);
            $center = Village::lockForUpdate()->findOrFail($village->id);
            abort_unless($actor->village_id === $center->id && $center->center_village_id === $center->id
                && $center->mayor_user_id === $actor->id, 403, '募集メッセージを変更できるのは現在の村長だけです。');

            // 同文の再送では日時を変えず、別の端末で変更された募集文の上書きも防ぐ。
            if ($center->recruitment_message !== $input['message']) {
                abort_if($center->recruitment_message !== $input['previous_message'], 409,
                    '募集メッセージが変わりました。最新の内容を確認してください。');
                $center->recruitment_message = $input['message'];
                $center->recruitment_updated_at = $input['message'] === null ? null : now();
                $center->save();
            }

            return $center->recruitmentDetails();
        }, 3);

        return response()->json($details)->header('Cache-Control', 'private, no-store');
    }
}
