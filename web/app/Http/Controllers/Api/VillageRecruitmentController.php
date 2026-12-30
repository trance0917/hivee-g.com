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
        return $this->save($request, $village, false);
    }

    /** 村の方針は村内向け。公開する募集メッセージとは別の宛先で編集する。 */
    public function policy(Request $request, Village $village): JsonResponse
    {
        return $this->save($request, $village, true);
    }

    private function save(Request $request, Village $village, bool $policy): JsonResponse
    {
        // 更新する列と上限はルートで固定し、リクエストで他の項目は指定させない。
        $label = $policy ? '村の方針' : '募集メッセージ';
        $limit = $policy ? 200 : 100;
        $input = $request->validate([
            // 空欄は削除。改行と絵文字は許し、表示を乱す制御文字や方向指定は受け付けない。
            'message' => ['bail', 'present', 'nullable', 'string', 'max:'.$limit, 'not_regex:/[\x00-\x09\x0B-\x1F\x7F-\x9F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u'],
            'previous_message' => ['present', 'nullable', 'string', 'max:'.$limit],
        ], [
            'message.max' => $label.'は'.$limit.'文字以内で入力してください。',
            'message.not_regex' => $label.'に使用できない文字が含まれています。',
        ]);

        $details = DB::transaction(function () use ($request, $village, $input, $policy, $label): array {
            // 移籍・村長交代と同じ順にロックし、画面を開いた後に権限が変わっても更新させない。
            $actor = User::lockForUpdate()->findOrFail($request->user()->id);
            $center = Village::lockForUpdate()->findOrFail($village->id);
            abort_unless($actor->village_id === $center->id && $center->center_village_id === $center->id
                && $center->mayor_user_id === $actor->id, 403, $label.'を変更できるのは現在の村長だけです。');

            // 同文の再送では日時を変えず、別の端末で変更された募集文・方針の上書きも防ぐ。
            $field = $policy ? 'policy_message' : 'recruitment_message';
            $timestamp = $policy ? 'policy_updated_at' : 'recruitment_updated_at';
            if ($center->{$field} !== $input['message']) {
                abort_if($center->{$field} !== $input['previous_message'], 409,
                    $label.'が変わりました。最新の内容を確認してください。');
                $center->{$field} = $input['message'];
                $center->{$timestamp} = $input['message'] === null ? null : now();
                $center->save();
            }

            return $policy ? $center->policyDetails() : $center->recruitmentDetails();
        }, 3);

        return response()->json($details)->header('Cache-Control', 'private, no-store');
    }
}
