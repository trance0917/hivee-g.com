<?php

namespace App\Http\Controllers\Api;

use App\Events\ChatRoomsChanged;
use App\Http\Controllers\Controller;
use App\Models\Village;
use App\Services\CharacterArrivals;
use App\Services\ExpeditionRules;
use App\Services\FairyRange;
use App\Services\WeaponEffects;
use App\Services\VillageTravelRoutes;
use App\Services\TravelBonuses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CharacterTravelController extends Controller
{
    // 村の有無と駐屯可否は独立している。経路の通行可否は妖精ごとに確認する。
    private const CANNOT_STATION = 'このマスには駐屯できません。';

    public function candidates(Request $request, Village $village, VillageTravelRoutes $routes): JsonResponse
    {
        abort_unless($village->allowsStationing(), 422, self::CANNOT_STATION);
        CharacterArrivals::settle($request->user()->id);
        // 入村直後も、認証時に読み込んだ所属ではなく現在の所属で距離・帰還と短縮率を揃える。
        $owner = $request->user()->fresh(['village:id,hex_id']);
        $characters = $owner->characters()->whereNotNull('specialty')->orderBy('slot')
            ->with(['equippedItems.equipmentDefinition.effects', 'equippedItems.equipmentDefinition.weaponType.effects',
                'equippedItems.equipmentDefinition.equipmentSet.effects'])->get();
        // 別の村に駐屯中でも、行き先や駐屯地ではなく本人の所属村の周囲を使う。
        $distances = $routes->toDestination($village->id, $characters->pluck('village_id')->unique()->all(),
            bonuses: TravelBonuses::forOwner($owner->id, $owner->village_id));
        // 乗り継ぎでも所属村からの上限は変わらない。全妖精共通の距離を一度だけ求める。
        $home = $owner->village;
        $homeDistance = $home ? ($routes->directDistances($home->hex_id, [$village->hex_id])[$village->hex_id] ?? null) : null;
        $candidates = $characters->map(function ($character) use ($village, $distances, $owner, $homeDistance) {
            $route = $distances[$character->village_id] ?? null;
            $effects = WeaponEffects::active($character, $character->equippedItems);
            $range = FairyRange::limit($character->level, $effects, false);
            return [
                'id' => $character->id,
                'name' => $character->name,
                'level' => $character->level,
                'specialty' => $character->specialty->value,
                'origin_id' => $character->village_id,
                'steps' => $route['steps'] ?? null,
                'distance' => $route['distance'] ?? null, 'home_distance' => $homeDistance, 'range' => $range,
                'seconds' => $route ? ExpeditionRules::timeLeg($route, $character->level, ExpeditionRules::speed($effects))['seconds'] : null,
                'path' => $route['path'] ?? null,
                'unavailable' => match (true) {
                    $character->harvest_expedition_id !== null => '収穫遠征中',
                    $character->boss_sortie_id !== null => '討伐中',
                    $character->destination_village_id !== null => '移動中',
                    $character->village_id === $village->id => 'ここに駐屯中',
                    !$route => '通行できる経路がありません',
                    $homeDistance === null => '所属村からの距離を確認できません',
                    $village->id !== $owner->village_id && $route['distance'] > $range => "範囲外（直線{$route['distance']}マス／上限{$range}マス）",
                    $homeDistance > $range => "範囲外（所属村から{$homeDistance}マス／上限{$range}マス）",
                    default => null,
                },
            ];
        })->sortBy(fn ($candidate) => $candidate['steps'] ?? PHP_INT_MAX)->values();

        return response()->json(['village_name' => $village->display_name, 'characters' => $candidates])
            ->header('Cache-Control', 'private, no-store');
    }

    public function depart(Request $request, Village $village, int $character, VillageTravelRoutes $routes,
        InitialDataController $initialData): JsonResponse
    {
        $quote = $request->validate([
            'origin_id' => ['required', 'integer'],
            'seconds' => ['required', 'integer', 'min:0'],
            'return_home' => ['sometimes', 'boolean'],
            'path' => ['sometimes', 'array', 'list'],
        ]);
        CharacterArrivals::settle($request->user()->id);
        DB::transaction(function () use ($request, $character, $village, $routes, $quote): void {
            // 移動と村の再選択が前後しても、旧テスト村の妖精を移動させない。所有権は先に検証する。
            $homeId = $request->user()->newQuery()->whereKey($request->user()->id)->sharedLock()->value('village_id');
            $traveler = $request->user()->characters()->lockForUpdate()->findOrFail($character);
            abort_unless($homeId, 409, '先に所属村を選んでください。');
            if ($request->boolean('return_home')) {
                abort_unless($homeId === $village->id, 409, '所属村が変わりました。バッグから帰還先を確認してください。');
            }
            abort_unless(!$traveler->boss_sortie_id && $traveler->specialty && !$traveler->harvest_expedition_id, 409, 'この妖精は移動できません。');
            abort_if($traveler->destination_village_id !== null, 409, 'このキャラクターは移動中です。');
            abort_if($traveler->village_id === $village->id, 409, 'すでにこのマスに駐屯しています。');
            abort_if((int) $quote['origin_id'] !== $traveler->village_id, 409, '駐屯地が変わりました。選び直してください。');

            // 見積もりの後に村・地形の設定が変わる場合がある。駐屯条件は目的地だけに適用する。
            $village = Village::query()->with(['terrain' => fn ($query) => $query->sharedLock()])
                ->sharedLock()->findOrFail($village->id);
            abort_unless($village->allowsStationing(), 422, self::CANNOT_STATION);

            // クライアントの秒数は見積もりの照合にのみ使う。期限は最新の地形で再計算する。
            $route = $routes->toDestination($village->id, [$traveler->village_id],
                bonuses: TravelBonuses::forOwner($request->user()->id, $homeId))[$traveler->village_id] ?? null;
            abort_unless($route, 422, '通行できる経路がありません。');
            // 所属村へだけは遠方からも帰還可能。申告フラグで他の目的地を許可しない。
            $effects = WeaponEffects::active($traveler);
            if ($homeId !== $village->id) {
                $range = FairyRange::limit($traveler->level, $effects, false);
                abort_if($route['distance'] > $range, 422, '駐屯できる範囲を超えています。');
                // 目的地が現在地のすぐ隣でも、所属村を基準に再判定する。
                if ($homeId !== $traveler->village_id) {
                    $homeHex = Village::whereKey($homeId)->value('hex_id');
                    $fromHome = $routes->directDistances($homeHex, [$village->hex_id]);
                    abort_if(($fromHome[$village->hex_id] ?? PHP_INT_MAX) > $range, 422, '所属村から駐屯できる範囲を超えています。');
                }
            }
            $route = ExpeditionRules::timeLeg($route, $traveler->level, ExpeditionRules::speed($effects));
            abort_if($route['seconds'] !== (int) $quote['seconds'], 409, '移動時間が変わりました。選び直してください。');
            // 同じ秒数でも道筋が変わった場合は、新しい経路を見てから出発してもらう。
            abort_if(isset($quote['path']) && $quote['path'] !== $route['path'], 409, '移動経路が変わりました。選び直してください。');
            $departure = now()->startOfSecond();
            // 駐屯していた時間だけHPを精算する。
            \App\Services\Bosses\FairyHealth::pause($traveler, $homeId, $departure->timestamp);
            $traveler->destination_village_id = $village->id;
            $traveler->stationed_at = null;
            // 経路と通過時刻を一緒に固定する。補正なしなら従来のマス列のまま保存できる。
            $traveler->travel_path = isset($route['offsets'])
                ? ['path' => $route['path'], 'offsets' => $route['offsets']] : $route['path'];
            $traveler->departed_at = $departure;
            $traveler->arrives_at = $departure->copy()->addSeconds($route['seconds']);
            $traveler->save();
            // 移動先への到着を待たず、出発した時点で元の広場の資格を再確認する。
            ChatRoomsChanged::notify($traveler->user_id);
        });

        return $initialData($request);
    }
}
