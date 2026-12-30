<?php

namespace App\Services;

use Illuminate\Support\Facades\Process;
use RuntimeException;

class GpsCellResolver
{
    /** 端末が指定したマスを信用せず、受け取った座標からサーバー側で解像度8のマスを求める。 */
    public function resolve(float $latitude, float $longitude): string
    {
        $message = '現在地のマスを確認できませんでした。少し待って再度お試しください。';
        try {
            // 座標がプロセス引数に残らないよう、標準入力で渡す。
            $result = Process::path(base_path())->timeout(3)
                ->input(json_encode([$latitude, $longitude], JSON_THROW_ON_ERROR))
                ->run(['node', 'resources/js/support/gps-harvest-cell.mjs']);
        } catch (RuntimeException) {
            abort(503, $message);
        }
        $hex = trim($result->output());
        abort_unless($result->successful() && preg_match('/\A88[0-9a-f]{13}\z/', $hex), 503, $message);

        return $hex;
    }
}
