<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\GpsHarvest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class GpsHarvestController extends Controller
{
    /** 開き直すだけなら測位不要。前回の結果も本人にのみ返す。 */
    public function status(Request $request, GpsHarvest $harvest): array
    {
        return $harvest->status($this->owner($request)->id);
    }

    public function preview(Request $request, GpsHarvest $harvest): array
    {
        return $harvest->preview($this->owner($request), $this->measurement($request));
    }

    public function store(Request $request, GpsHarvest $harvest): array
    {
        return $harvest->collect($this->owner($request)->id, $this->measurement($request, true));
    }

    private function owner(Request $request): User
    {
        // 別タブでのアカウント切替後に、前の画面から位置情報を送っても収穫させない。
        $owner = $request->user();
        $viewer = $request->header('X-World-User-Id');
        abort_if($viewer !== null && $viewer !== (string) $owner->id, 409, 'ログイン状態が変わりました。画面を更新してください。');
        // 村選択中は前回結果の取得・現在地の確認・収穫のすべてを止める。
        GpsHarvest::requireMembership($owner);

        return $owner;
    }

    private function measurement(Request $request, bool $confirm = false): array
    {
        // 測位値はURLから受け取らない。マスIDは確認画面と同じ場所かを照合するためだけに使う。
        $rules = [
            'latitude' => ['bail', 'required', 'numeric:strict', 'between:-90,90'],
            'longitude' => ['bail', 'required', 'numeric:strict', 'between:-180,180'],
            'accuracy' => ['bail', 'required', 'numeric:strict', 'gt:0', 'max:100'],
            'measured_at' => ['bail', 'required', 'integer:strict'],
        ];
        if ($confirm) {
            $rules['hex_id'] = ['required', 'string', 'regex:/\A88[0-9a-f]{13}\z/'];
            $rules['request_id'] = ['required', 'string', 'uuid'];
        }

        return Validator::make($request->json()->all(), $rules, [
            'latitude.*' => '現在地を確認できません。もう一度測位してください。',
            'longitude.*' => '現在地を確認できません。もう一度測位してください。',
            'accuracy.*' => '位置情報の精度が足りません。誤差100m以内の場所で再度測位してください。',
            'measured_at.*' => '測位時刻を確認できません。もう一度測位してください。',
            'hex_id.*' => '現在地のマスをもう一度確認してください。',
            'request_id.*' => '現地収穫を開き直してください。',
        ])->validate();
    }
}
