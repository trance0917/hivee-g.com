<?php

namespace Database\Migrations\Support;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** 地形整理の各差分で同じ参照を解消する。対象の地形・品目は各時点の定義に固定する。 */
abstract class RetireTerrainHarvests extends Migration
{
    final protected function retire(array $plan, bool $renamePark = false): void
    {
        $terrains = array_keys($plan);
        $codes = array_merge(...array_column($plan, 'items'));
        if (! $terrains || count($codes) !== count($terrains) * 7 || count(array_unique($codes)) !== count($codes)) {
            throw new RuntimeException('廃止地形・収穫品の移行定義を確認してください。');
        }

        DB::transaction(function () use ($plan, $terrains, $codes, $renamePark): void {
            $remaining = DB::table('terrains')->whereIn('code', array_unique(array_column($plan, 'replacement')))->lockForUpdate()->pluck('code');
            $slots = DB::table('terrain_harvest_items')->whereIn('terrain_code', $terrains);
            $linked = (clone $slots)->lockForUpdate()->pluck('item_id');
            $items = DB::table('items')->whereIn('code', $codes)->lockForUpdate()->get(['id', 'code', 'category_id']);
            $ids = $items->pluck('id')->all();
            $category = DB::table('item_categories')->where('code', 'harvest')->value('id');

            // 管理画面で別の品が割り当てられた場合や、他地形と共有している場合は削除範囲を広げない。
            if ($linked->diff($ids)->isNotEmpty() || $items->contains(fn ($item) => (int) $item->category_id !== (int) $category
                || ! in_array($item->code, $codes, true))) {
                throw new RuntimeException('廃止地形の収穫枠または品目カテゴリが初期定義と異なります。対象品の設定を確認してください。');
            }
            if (DB::table('terrain_harvest_items')->whereNotIn('terrain_code', $terrains)->whereIn('item_id', $ids)->exists()) {
                throw new RuntimeException('残す地形にも廃止品が割り当てられています。共有する収穫枠を確認してください。');
            }

            // マスの行・隣接・所属・進行状況・個別フラグは維持し、城だけ遺跡、それ以外は平地にする。
            foreach (array_unique(array_column($plan, 'replacement')) as $destination) {
                $sources = array_keys(array_filter($plan, fn ($entry) => $entry['replacement'] === $destination));
                $cells = DB::table('villages')->whereIn('terrain_code', $sources);
                if (! $remaining->containsStrict($destination) && (clone $cells)->exists()) {
                    throw new RuntimeException("置換先の地形 {$destination} がありません。");
                }
                $cells->update(['terrain_code' => $destination]);
            }
            // 公園の改称は最初の差分に限る。後の管理画面での変更を上書きしない。
            if ($renamePark) {
                DB::table('terrains')->where('code', 'park')->update(['name' => '緑地']);
            }
            $slots->delete();

            if ($ids) {
                $this->removeIngredients($ids);
                $this->removeOffers($ids);
                $this->removeDrops($ids);
                $this->removeTreasures($ids);
                $this->removePreferences($ids);
                $this->removeRewards($ids, $codes);

                // 配布元と所持データの両方を片付ける。無関係の在庫や決済・奉納の確定記録は残す。
                foreach (['player_reward_claims', 'operator_gifts', 'user_harvest_collection', 'inventory_uses',
                    'inventory_discards', 'character_items', 'user_items'] as $table) {
                    if (Schema::hasTable($table)) {
                        DB::table($table)->whereIn('item_id', $ids)->delete();
                    }
                }
                DB::table('items')->whereIn('id', $ids)->delete();
            }
            DB::table('terrains')->whereIn('code', $terrains)->delete();
        }, 3);
    }

    private function removeIngredients(array $ids): void
    {
        if (! Schema::hasTable('craft_recipe_ingredients')) {
            return;
        }

        // 初期武器はヨシの茎だけを外す。独自レシピが材料なしで製作できる状態にはしない。
        $lines = DB::table('craft_recipe_ingredients')->whereIn('item_id', $ids);
        $recipes = (clone $lines)->lockForUpdate()->pluck('recipe_id')->unique();
        $lines->delete();
        $kept = DB::table('craft_recipe_ingredients')->whereIn('recipe_id', $recipes)->pluck('recipe_id');
        if ($recipes->diff($kept)->isNotEmpty()) {
            throw new RuntimeException('材料がすべてなくなる製作レシピがあります。先に残す材料を設定してください。');
        }
    }

    private function removeOffers(array $ids): void
    {
        // 価格・提供割合を自動調整しない。廃止品を含むセット・ガチャだけを非公開にする。
        foreach ([
            ['shop_bundles', 'shop_bundle_items', 'bundle_id'],
            ['shop_gachas', 'shop_gacha_prizes', 'gacha_id'],
        ] as [$parent, $table, $key]) {
            if (Schema::hasTable($table)) {
                $offers = DB::table($table)->whereIn('item_id', $ids);
                DB::table($parent)->whereIn('id', (clone $offers)->select($key))->update(['is_active' => false]);
                $offers->delete();
            }
        }

        if (! Schema::hasTable('login_bonus_rewards')) {
            return;
        }
        // 旧通貨の廃止時と同じく、候補数が選択数を下回る日だけ調整する。
        $lines = DB::table('login_bonus_rewards')->whereIn('item_id', $ids);
        $days = (clone $lines)->lockForUpdate()->pluck('streak_day')->unique();
        $lines->delete();
        foreach ($days as $day) {
            $settings = DB::table('login_bonus_days')->where('streak_day', $day);
            $count = DB::table('login_bonus_rewards')->where('streak_day', $day)->count();
            if (! $count && (int) $day === 0) {
                $bell = DB::table('items')->where('code', 'twin_harvest_bell')->sole();
                DB::table('login_bonus_rewards')->insert(['streak_day' => 0, 'item_id' => $bell->id, 'quantity' => 1]);
                $count = 1;
            }
            if (! $count) {
                $settings->delete();
            } else {
                $settings->where('select_count', '>', $count)->update(['select_count' => $count]);
            }
        }
    }

    private function removeDrops(array $ids): void
    {
        // 妖精とGPSは在庫が別。最後の候補がなくなったグレードだけ抽選を止める。
        foreach (['village_special_drop', 'village_gps_drop'] as $prefix) {
            if (! Schema::hasTable($prefix.'_items')) {
                continue;
            }
            $lines = DB::table($prefix.'_items')->whereIn('item_id', $ids);
            $slots = (clone $lines)->select('village_id', 'rarity')->distinct()->get();
            $lines->delete();
            foreach ($slots as $slot) {
                if (DB::table($prefix.'_items')->where('village_id', $slot->village_id)->where('rarity', $slot->rarity)->doesntExist()) {
                    DB::table($prefix.'_tables')->where('village_id', $slot->village_id)->update([$slot->rarity.'_rate_bps' => 0]);
                }
            }
        }
    }

    private function removeTreasures(array $ids): void
    {
        if (! Schema::hasTable('treasure_chests')) {
            return;
        }
        DB::table('treasure_finds')->whereIn('item_id', $ids)->delete();
        $chests = DB::table('treasure_chests')->whereIn('item_id', $ids)->lockForUpdate()->pluck('id');
        foreach ($chests as $chest) {
            $box = DB::table('treasure_chests')->where('id', $chest);
            $previous = DB::table('treasure_finds')->where('chest_id', $chest)->latest('id')->first();
            if ($previous) {
                // 過去に別の品が入っていた箱は、その発見記録を残すため直前の有効な内容で停止する。
                $box->update(['enabled' => false, 'item_id' => $previous->item_id, 'quantity' => $previous->quantity]);
            } else {
                $box->delete();
            }
        }
    }

    private function removePreferences(array $ids): void
    {
        if (! Schema::hasTable('spirit_tree_preferences')) {
            return;
        }
        // 廃止品を含む期間だけ無効にし、次の閲覧時に残った収穫物から全村共通で再抽選する。
        foreach (DB::table('spirit_tree_preferences')->lockForUpdate()->get() as $row) {
            $picks = json_decode($row->picks, true, flags: JSON_THROW_ON_ERROR);
            if (array_intersect($ids, array_column($picks, 'item_id'))) {
                DB::table('spirit_tree_preferences')->where('starts_on', $row->starts_on)->delete();
            }
        }
    }

    private function removeRewards(array $ids, array $codes): void
    {
        $byId = array_fill_keys($ids, true);
        $byCode = array_fill_keys($codes, true);
        // 帰着待ちの再付与を防ぎ、再送時にも旧品を表示しない。受取日・待機時間・遠征の進行は変えない。
        foreach ([
            ['harvest_expedition_members', 'id', 'rewards', null],
            ['gps_harvest_states', 'user_id', 'result', null],
            ['character_harvests', 'id', 'rewards', 'created_at'],
            ['login_bonus_claims', 'id', 'rewards', 'granted_at'],
        ] as [$table, $key, $column, $time]) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            DB::table($table)->select($key, $column)->whereNotNull($column)->lockForUpdate()
                ->chunkById(250, function ($rows) use ($table, $key, $column, $time, $byId, $byCode) {
                    foreach ($rows as $row) {
                        $data = json_decode($row->$column, true, flags: JSON_THROW_ON_ERROR);
                        $lines = $column === 'result' ? ($data['rewards'] ?? []) : $data;
                        $kept = array_values(array_filter($lines, static function ($item) use ($table, $byId, $byCode) {
                            $id = $item['item_id'] ?? ($table === 'login_bonus_claims' ? ($item['id'] ?? null) : null);

                            return ! isset($byId[$id]) && ! isset($byCode[$item['code'] ?? '']);
                        }));
                        if (count($kept) === count($lines)) {
                            continue;
                        }
                        if ($column === 'result') {
                            $data['rewards'] = $kept;
                        } else {
                            $data = $kept;
                        }
                        $changes = [$column => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
                        if ($time) {
                            // 旧MySQLの自動更新で履歴に移行時刻を記録させない。
                            $changes[$time] = DB::raw($time);
                        }
                        DB::table($table)->where($key, $row->$key)->update($changes);
                    }
                }, $key);
        }
    }

    public function down(): void
    {
        // 元の地形配置・個人別の在庫は逆算できない。空のマスタだけを戻す操作を禁止する。
        throw new RuntimeException('廃止した地形と収穫物の復旧には移行前のDBと画像が必要です。');
    }
}
