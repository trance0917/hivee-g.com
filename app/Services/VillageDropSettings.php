<?php

namespace App\Services;

use App\Enums\VillageDropSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class VillageDropSettings
{
    /** 率と在庫を同じ版にまとめ、別村・別方式のフォームを流用しても上書きできないようにする。 */
    public function snapshot(int $villageId, VillageDropSource $source, bool $lock = false): array
    {
        $rates = DB::table($source->ratesTable())->where('village_id', $villageId);
        $stock = DB::table($source->itemsTable())->where('village_id', $villageId)->orderBy('id');
        if ($lock) {
            // 収穫時のロック順と合わせる。最後の1個が配布された直後の保存も競合として扱う。
            $rates->lockForUpdate();
            $stock->lockForUpdate();
        }
        $rate = $rates->first();
        $rows = $stock->get()->map(fn ($row) => (array) $row)->all();

        return [
            'normal' => (int) ($rate->normal_rate_bps ?? 0),
            'rare' => (int) ($rate->rare_rate_bps ?? 0),
            'stock' => $rows,
            'version' => hash('sha256', json_encode([$villageId, $source->value, $rate, $rows], JSON_THROW_ON_ERROR)),
        ];
    }

    public function save(string $hex, VillageDropSource $source, array $input): void
    {
        $normal = $this->basisPoints($input['normal_rate']);
        $rare = $this->basisPoints($input['rare_rate']);
        if ($normal + $rare > 10000) {
            throw ValidationException::withMessages(['rare_rate' => 'ノーマルとレアの合計は100％以内にしてください。']);
        }
        $items = $input['items'] ?? [];
        $ids = array_unique(array_map('intval', array_column($items, 'item_id')));
        if (count($ids) !== DB::table('items')->whereIn('id', $ids)->count()) {
            throw ValidationException::withMessages(['items' => '存在しない品目が含まれています。']);
        }
        foreach (['normal' => $normal, 'rare' => $rare] as $rarity => $rate) {
            if ($rate && ! in_array($rarity, array_column($items, 'rarity'), true)) {
                throw ValidationException::withMessages(['items' => '当選率を設定した枠には品目を配置してください。']);
            }
        }

        DB::transaction(function () use ($hex, $source, $input, $items, $normal, $rare) {
            // 設定がない村への同時初回登録は、必ず存在する村の行で直列化する。
            $villageId = (int) DB::table('villages')->where('hex_id', $hex)->lockForUpdate()->firstOrFail()->id;
            $state = $this->snapshot($villageId, $source, true);
            if (! hash_equals($state['version'], $input['version'])) {
                throw ValidationException::withMessages(['version' => '設定または在庫が変わりました。最新の内容を確認し、もう一度編集してください。']);
            }
            $key = ['village_id' => $villageId];
            if (! $items) {
                // 解除時は選択した方式の明細だけを外部キーで連動削除する。図鑑の履歴は維持する。
                DB::table($source->ratesTable())->where($key)->delete();

                return;
            }
            // 両方式とも主キーは村ID。SQLiteのWITHOUT ROWIDでも更新対象を村IDで特定する。
            DB::table($source->ratesTable())->upsert([
                $key + ['normal_rate_bps' => $normal, 'rare_rate_bps' => $rare],
            ], ['village_id'], ['normal_rate_bps', 'rare_rate_bps']);
            $remaining = collect($state['stock'])->keyBy(fn ($row) => $row['rarity'].'-'.$row['item_id']);
            $seen = [];
            foreach ($items as $item) {
                $id = (int) $item['item_id'];
                $slot = $item['rarity'].'-'.$id;
                if (isset($seen[$slot])) {
                    throw ValidationException::withMessages(['items' => '同じ枠には同じ品目を複数回配置できません。']);
                }
                $seen[$slot] = true;
                $old = $remaining->pull($slot);
                $quantity = (int) $item['remaining_quantity'];
                // 配置済みの個数は補充した分だけ増やす。減数や重みの変更では配布済み分を復活させない。
                $initial = $old ? $old['initial_quantity'] + max(0, $quantity - $old['remaining_quantity']) : $quantity;
                if ($initial < 1 || $initial > 4294967295) {
                    throw ValidationException::withMessages(['items' => '新規配置は1個以上、補充分を含めて4,294,967,295個以内にしてください。']);
                }
                $values = ['initial_quantity' => $initial, 'remaining_quantity' => $quantity, 'weight' => (int) $item['weight']];
                if ($old) {
                    DB::table($source->itemsTable())->where('id', $old['id'])->update($values);
                } else {
                    DB::table($source->itemsTable())->insert($key + ['item_id' => $id, 'rarity' => $item['rarity']] + $values);
                }
            }
            // 既存の並び順と配置IDを残し、フォームから明示的に外された行だけを撤去する。
            if ($remaining->isNotEmpty()) {
                DB::table($source->itemsTable())->where($key)->whereIn('id', $remaining->pluck('id'))->delete();
            }
        }, 3);
    }

    /** ブラウザの％表記を小数計算せず、0.01％単位の整数に変換する。 */
    private function basisPoints(string $value): int
    {
        [$whole, $fraction] = array_pad(explode('.', $value), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }
}
