<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Village;
use App\Services\CharacterArrivals;
use App\Services\VillageTravelRoutes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CharacterTravelController extends Controller
{
    public function candidates(Request $request, Village $village, VillageTravelRoutes $routes): JsonResponse
    {
        CharacterArrivals::settle($request->user()->id);
        $characters = $request->user()->characters()->orderBy('slot')
            ->get(['id', 'name', 'level', 'specialty', 'village_id', 'destination_village_id']);
        $distances = $routes->toDestination($village->id, $characters->pluck('village_id')->unique()->all());
        $candidates = $characters->map(function ($character) use ($village, $distances) {
            $route = $distances[$character->village_id] ?? null;
            return [
                'id' => $character->id,
                'name' => $character->name,
                'level' => $character->level,
                'specialty' => $character->specialty->value,
                'origin_id' => $character->village_id,
                'steps' => $route['steps'] ?? null,
                'seconds' => $route['seconds'] ?? null,
                'path' => $route['path'] ?? null,
                'unavailable' => match (true) {
                    $character->destination_village_id !== null => '移動中',
                    $character->village_id === $village->id => 'ここに駐屯中',
                    !$route => '通行できる経路がありません',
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
            'path' => ['sometimes', 'array', 'list'],
        ]);
        CharacterArrivals::settle($request->user()->id);
        DB::transaction(function () use ($request, $character, $village, $routes, $quote): void {
            $traveler = $request->user()->characters()->lockForUpdate()->findOrFail($character);
            abort_if($traveler->destination_village_id !== null, 409, 'このキャラクターは移動中です。');
            abort_if($traveler->village_id === $village->id, 409, 'すでにこの村に駐屯しています。');
            abort_if((int) $quote['origin_id'] !== $traveler->village_id, 409, '駐屯地が変わりました。選び直してください。');

            // クライアントの秒数は見積もりの照合にのみ使う。期限は最新の地形で再計算する。
            $route = $routes->toDestination($village->id, [$traveler->village_id])[$traveler->village_id] ?? null;
            abort_unless($route, 422, '通行できる経路がありません。');
            abort_if($route['seconds'] !== (int) $quote['seconds'], 409, '移動時間が変わりました。選び直してください。');
            // 同じ秒数でも道筋が変わった場合は、新しい経路を見てから出発してもらう。
            abort_if(isset($quote['path']) && $quote['path'] !== $route['path'], 409, '移動経路が変わりました。選び直してください。');
            $departure = now()->startOfSecond();
            $traveler->destination_village_id = $village->id;
            $traveler->stationed_at = null;
            $traveler->travel_path = $route['path'];
            $traveler->departed_at = $departure;
            $traveler->arrives_at = $departure->copy()->addSeconds($route['seconds']);
            $traveler->save();
        });

        return $initialData($request);
    }
}
