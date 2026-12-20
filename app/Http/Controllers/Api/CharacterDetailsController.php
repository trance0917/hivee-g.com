<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CharacterArrivals;
use App\Services\CharacterBag;
use App\Services\WeaponEffects;
use App\Services\WarehouseStock;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CharacterDetailsController extends Controller
{
    public function __invoke(Request $request, int $character, CharacterBag $bag): array
    {
        $owner = $request->user();
        CharacterArrivals::settle($owner->id);

        return DB::transaction(function () use ($owner, $character, $bag) {
            $fairy = $owner->characters()->whereNotNull('specialty')
                ->with(['stayVillage.terrain', 'destinationVillage.terrain'])->findOrFail($character);

            return [
                'id' => $fairy->id, 'name' => $fairy->name, 'specialty' => $fairy->specialty->value,
                // 妖精の詳細と地図で同じサムネイルを表示する。
                'avatar_url' => $fairy->avatar_url,
                'level' => $fairy->level, 'exp_progress_percent' => $fairy->exp_progress_percent,
                'garrison' => $fairy->stayVillage?->display_name, 'moving_to' => $fairy->destinationVillage?->display_name,
                'expedition_id' => $fairy->harvest_expedition_id,
                'has_eagle' => DB::table('user_items as s')->join('items as i', 'i.id', '=', 's.item_id')
                    ->where('s.user_id', $owner->id)->where('i.code', 'basket_eagle')->whereColumn('s.quantity', '>', 's.reserved_quantity')->exists(),
                'bag' => $bag->bagLoad($fairy, WeaponEffects::active($fairy)) + ['items' => $bag->contents($fairy)],
            ];
        });
    }

    public function collect(Request $request, int $character, CharacterBag $bag)
    {
        $reference = $request->validate(['reference' => ['required', 'uuid']])['reference'];
        DB::transaction(function () use ($request, $character, $reference, $bag) {
            $owner = User::lockForUpdate()->findOrFail($request->user()->id);
            $fairy = $owner->characters()->whereNotNull('specialty')->lockForUpdate()->findOrFail($character);
            $used = DB::table('inventory_uses')->where('user_id', $owner->id)->where('reference', $reference)->first();
            if ($used) {
                abort_unless($used->effect_code === 'eagle_collection' && (int) $used->value === $character, 409, 'この操作はすでに処理されています。');
                return;
            }
            // 戦闘不能時の荷物抽選を回避できないよう、帰着まで回収を止める。
            abort_unless(! $fairy->boss_sortie_id && $fairy->village_id && ! $fairy->destination_village_id && ! $fairy->arrives_at && ! $fairy->harvest_expedition_id, 409, '駐屯中の妖精に使えます。');
            abort_if($bag->contents($fairy)->isEmpty(), 409, 'バッグは空です。');
            $item = DB::table('items')->where('code', 'basket_eagle')->first();
            abort_unless($item, 409, '籠持ちの大鷲を所持していません。');
            WarehouseStock::change($owner->id, $item->id, -1);
            WarehouseStock::unload($owner->id, $character);
            DB::table('inventory_uses')->insert(['user_id' => $owner->id, 'item_id' => $item->id,
                'effect_code' => 'eagle_collection', 'value' => $character, 'reference' => $reference, 'used_at' => now()]);
        }, 3);

        return response()->noContent();
    }
}
