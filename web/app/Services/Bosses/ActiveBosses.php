<?php

namespace App\Services\Bosses;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ActiveBosses
{
    // 全国一覧と出現案内で、予告・討伐済み・最終戦の集計待ちを同じ境界で除外する。
    public static function query(int $now): Builder
    {
        return self::locations()
            ->whereNull('b.ended_at')->where('b.visible_at', '<=', $now)->where('b.starts_at', '<=', $now)
            ->where('b.ends_at', '>', $now)->where('b.hp', '>', 0);
    }

    // 終了後も開いている討伐チャットと全国一覧で、出現場所の名前と地図座標を揃える。
    public static function locations(): Builder
    {
        return DB::table('boss_events as b')->join('villages as v', 'v.id', '=', 'b.village_id')
            ->join('terrains as t', 't.code', '=', 'v.terrain_code')
            ->leftJoin('prefectures as p', fn ($join) => $join->on('p.id', '=', 'v.prefecture_id')->whereNull('p.deleted_at'))
            ->select(['b.id', 'b.starts_at', 'b.ends_at', 'b.hp', 'b.rules->hp as max', 'b.rules->name as name', 'b.rules->code as code',
                'v.hex_id', 'v.latitude', 'v.longitude', 'v.name as village', 't.name as terrain', 'p.id as prefecture_id', 'p.name as prefecture']);
    }

    // 地図へ移動するための情報だけを共有する。詳細用の署名は移動後の地図から取得する。
    public static function pin(object $event): array
    {
        return [
            'id' => (int) $event->id, 'name' => $event->name,
            'place' => trim($event->prefecture.' '.($event->village ?: $event->terrain)),
            'hex' => $event->hex_id, 'lat' => (float) $event->latitude, 'lng' => (float) $event->longitude,
        ];
    }
}
