<?php

namespace Tests\Feature;

use App\Models\BossEvent;
use App\Services\Bosses\Catalog;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\WorldFixture;
use Tests\TestCase;

final class RenameYokaiBossesTest extends TestCase
{
    use WorldFixture;

    private const MIGRATION = 'migrations/2026_12_20_070000_rename_yokai_bosses.php';

    public function test_fresh_and_upgraded_materials_match_without_replacing_stock_or_custom_fields(): void
    {
        // 新規構築は最初から現行カタログを投入する。差分を通しても同じIDと内容を保つ。
        $migration = require database_path(self::MIGRATION);
        $read = static fn () => DB::table('items')->orderBy('id')->get()->map(fn ($row) => (array) $row)->keyBy('code')->all();
        $fresh = $read();
        $migration->up();
        $this->assertSame($fresh, $read());

        $migration->down();
        foreach (['tomori' => 'ヨイカガリの提灯', 'shio' => 'ベニガラの虹真珠', 'gonta' => 'ザンガの金印', 'yuki' => 'シラハヤテの氷冠'] as $code => $name) {
            $this->assertDatabaseHas('items', ['code' => "boss_{$code}_3", 'name' => $name]);
        }

        $stock = ['user_id' => 1, 'item_id' => $fresh['boss_yuki_3']['id'], 'quantity' => 8, 'reserved_quantity' => 2];
        DB::table('user_items')->insert($stock);
        DB::table('items')->where('code', 'boss_gonta_3')->update(['name' => '特別な金印']);
        DB::table('items')->where('code', 'boss_shio_7')->update(['description' => '限定の説明']);
        $fresh['boss_gonta_3']['name'] = '特別な金印';
        $fresh['boss_shio_7']['description'] = '限定の説明';
        $migration->up();
        $migration->up();
        $this->assertSame($fresh, $read());
        $this->assertDatabaseHas('user_items', $stock);
    }

    public function test_only_standard_labels_change_in_event_rules_and_paid_rewards(): void
    {
        (require database_path('migrations/2026_12_17_020000_create_boss_templates.php'))->up();
        $migration = require database_path(self::MIGRATION);
        $migration->down();

        // 通常ドロップを別のボスから選び、独自名の霊的素材と同じ品目の複数当選も再現する。
        $templates = Catalog::templates();
        $material = $templates['tomori']['loot'][3];
        $custom = ['name' => '海の記憶'] + $templates['shio']['loot'][7];
        $rules = [
            'name' => 'ベニガラ', 'loot' => [$material, $custom, $templates['yuki']['loot'][7]],
            'rates' => [[100], [100], [99.9, 0.1]],
        ] + $templates['shio'];
        $event = BossEvent::create([
            'village_id' => 1, 'rules' => $rules, 'hp' => 42, 'visible_at' => 1, 'starts_at' => 2,
            'period' => 900, 'ends_at' => 3602, 'next_at' => 902,
        ]);
        $template = ['boss_code' => 'shio', 'name' => 'ベニガラ', 'settings' => json_encode(['drop_ids' => [[$material['id']], [$custom['id']]]])];
        DB::table('boss_templates')->insert($template);
        $rewards = [
            $material + ['pool' => 0, 'character' => 1],
            $material + ['pool' => 1, 'character' => null],
            $custom + ['pool' => 2, 'character' => null],
        ];
        $paid = ['event_id' => $event->id, 'user_id' => 1, 'paid_at' => 901];
        $pending = ['event_id' => $event->id, 'user_id' => 2, 'paid_at' => null, 'rewards' => null];
        DB::table('boss_payouts')->insert([$paid + ['rewards' => json_encode($rewards)], $pending]);
        $readRewards = static fn () => json_decode(DB::table('boss_payouts')->where('user_id', 1)->value('rewards'), true, flags: JSON_THROW_ON_ERROR);

        $migration->up();
        $migration->up();
        $expected = $rules;
        $expected['name'] = '栄螺鬼';
        $expected['loot'][0]['name'] = '衣蛸の夜光衣';
        $expected['loot'][2]['name'] = '烏天狗の御魂';
        $this->assertSame($expected, $event->refresh()->rules);
        $expectedRewards = $rewards;
        $expectedRewards[0]['name'] = $expectedRewards[1]['name'] = '衣蛸の夜光衣';
        $this->assertSame($expectedRewards, $readRewards());
        $this->assertDatabaseHas('boss_events', ['id' => $event->id, 'hp' => 42, 'next_at' => 902]);
        $this->assertDatabaseHas('boss_templates', $template);
        $this->assertDatabaseHas('boss_payouts', $paid);
        $this->assertDatabaseHas('boss_payouts', $pending);

        // 巻き戻し時にも、運営が後から付けた独自名は残す。
        $event->update(['rules' => ['name' => '春の主'] + $expected]);
        $migration->down();
        $this->assertSame(['name' => '春の主'] + $rules, $event->refresh()->rules);
        $this->assertSame($rewards, $readRewards());
    }
}
