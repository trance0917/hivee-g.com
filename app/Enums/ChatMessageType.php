<?php

namespace App\Enums;

/**
 * hivee のチャット区分。
 * カラーリングは React で管理し、DB には色を保存しない。
 */
enum ChatMessageType: int
{
    case VillageLocal = 1;    // なし: 現在いる村
    case VillageMember = 2;   // #: 所属する村
    case Global = 3;          // **: 全体
    case Direct = 4;          // @: 個人
    case Prefecture = 5;      // *: 所属都道府県
    case Alliance = 6;        // ##: 村の同盟
    case Nearby3 = 7;        // 叫ぶ（現在地を含む3段）
    case Nearby6 = 8;        // 叫ぶ（現在地を含む6段）

    /** H3の移動回数。表示上は現在地を1段目と数える。 */
    public function radius(): ?int
    {
        return match ($this) {
            self::Nearby3 => 2,
            self::Nearby6 => 5,
            default => null,
        };
    }
}
