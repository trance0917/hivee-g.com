<?php

namespace App\Services\Bosses;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class Catalog
{
    // コードは永続。調整時は新しい出現だけに設定を複写する。
    // 妖怪への交代後も既存の所持品・開催テンプレートと同じ順序で素材を割り当てる。
    public const BOSSES = [
        'tomori' => ['衣蛸', '深海', 6000, 45, 60, 90, 125, ['吸盤', '夜光墨', '発光腺', '夜光衣'], [[76, 20, 4, 0], [45, 35, 17, 3], [60, 28, 10, 2]]],
        'shio' => ['栄螺鬼', '浅瀬', 1500, 20, 45, 100, 125, ['巻き貝', '大ばさみ', '紅珊瑚', '虹真珠'], [[85, 14, 1, 0], [58, 30, 11, 1], [68, 24, 7, 1]]],
        'gonta' => ['山童', '山', 3600, 32, 55, 125, 100, ['革袋', '赤鉢巻', '紅葉の留め具', '霊木核'], [[80, 17, 3, 0], [51, 32, 15, 2], [65, 25, 9, 1]]],
        'yuki' => ['烏天狗', '高山', 9600, 60, 75, 125, 85, ['綿毛', '風切羽', '紅羽', '神風羽'], [[70, 24, 6, 0], [40, 36, 20, 4], [55, 30, 12, 3]]],
    ];

    public static function supplies(): array
    {
        $out = [];
        foreach ([
            'fruit' => [['陽光の果実', '紅蓮の果実', '暁天の果実'], [10, 30, 50], '攻撃力＋', '%'],
            'wing' => [['そよ風の羽', '疾風の羽', '神風の羽'], [1, 2, 3], '攻撃回数＋', '回'],
            'dew' => [['朝露の雫', '清泉の雫', '生命の雫'], [10, 30, 50], '最大HP＋', '%'],
            'guard' => [['若葉の加護', '古樹の加護', '精霊の加護'], [20, 40, 60], '被ダメージ−', '%'],
            'heal' => [['癒しの小瓶', '癒しの薬瓶', '癒しの大瓶', '癒しの霊薬'], [30, 50, 100, 200], 'HP回復＋', ''],
        ] as $kind => [$names,$values,$label,$unit]) {
            foreach ($values as $i => $value) {
                $out["boss_{$kind}_{$value}"] = ['name' => $names[$i], 'kind' => $kind, 'value' => $value, 'label' => $label.$value.$unit, 'tier' => $i];
            }
        }

        return $out;
    }

    public static function goods(): array
    {
        $goods = [];
        $grades = ['normal', 'rare', 'super_rare', 'epic'];
        foreach (self::BOSSES as $code => $b) {
            // 素材にはボスの固有名をそのまま使う。開催ごとの表示名には連動させない。
            $prefix = $b[0].'の';
            foreach (array_merge($b[7], ['息吹', '残響', '魂火', '御魂']) as $i => $label) {
                $goods["boss_{$code}_{$i}"] = [$prefix.$label, 'other', $grades[$i % 4], $b[0].($i < 4 ? 'との戦いで得られる素材。' : 'の討伐で手に入る霊的素材。')];
            }
        }
        foreach (self::supplies() as $code => $s) {
            $goods[$code] = [$s['name'], 'consumable', $grades[$s['tier']], $s['label'].($s['kind'] === 'heal' ? '。駐屯中・討伐待機中に使用。' : '。討伐への派遣1回の間有効。')];
        }

        return $goods;
    }

    // 標準素材と追加品は同じマスタを参照し、画像に必要なカテゴリも開催に記録する。
    public static function rewardItems(): Builder
    {
        return DB::table('items as i')->join('item_categories as c', 'c.id', '=', 'i.category_id')
            ->select('i.id', 'i.code', 'i.name', 'i.rarity', 'c.code as category');
    }

    public static function templates(): array
    {
        $items = self::rewardItems()->whereIn('i.code', array_keys(self::goods()))->get()->keyBy('code');
        $result = [];
        foreach (self::BOSSES as $code => [$name,$area,$hp,$counter,$exp,$hunt,$gather,,$rates]) {
            $loot = array_map(fn ($i) => (array) $items["boss_{$code}_{$i}"], range(0, 7));
            $result[$code] = compact('code', 'name', 'area', 'hp', 'counter', 'exp', 'hunt', 'gather', 'rates', 'loot');
        }

        return $result;
    }
}
