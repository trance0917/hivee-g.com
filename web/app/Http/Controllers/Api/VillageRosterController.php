<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Character;
use App\Models\User;
use App\Models\Village;
use App\Services\CharacterArrivals;
use App\Services\VillageTravelRoutes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;

class VillageRosterController extends Controller
{
    public function residents(Village $village): JsonResponse
    {
        $residents = $this->page($village->residents()->select(['id', 'name', 'avatar', 'village_joined_at']), 'village_joined_at');

        return response()->json([
            'data' => $residents->getCollection()->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                // 同名の村人を区別し、一覧を開いた時点の村長だけに印を付ける。
                'is_mayor' => $user->id === $village->mayor_user_id,
                'avatar_url' => $user->avatar_url,
                'joined_on' => $user->village_joined_at?->toDateString(),
            ]),
            'next_cursor' => $residents->nextCursor()?->encode(),
        ]);
    }

    public function fairies(Village $village, VillageTravelRoutes $routes): JsonResponse
    {
        CharacterArrivals::settle(destinationVillageId: $village->id);
        $fairies = $this->page($village->stationedCharacters()
            ->select(['id', 'user_id', 'name', 'level', 'specialty', 'stationed_at'])
            ->with(['user:id,village_id', 'user.village:id,name,terrain_code', 'user.village.terrain:code,name']), 'stationed_at');

        // 所属村からこの駐屯地まで、移動候補と同じ通行条件・地形係数で計算する。
        // 同じ所属村はまとめ、今回の50体に遠方の村がなければ地図グラフも読み込まない。
        $homes = $fairies->getCollection()->pluck('user.village_id')->filter(fn ($id) => $id && $id !== $village->id)->unique()->values();
        $distances = $routes->toDestination($village->id, $homes->all());

        return response()->json([
            'data' => $fairies->getCollection()->map(function (Character $fairy) use ($distances, $village) {
                $home = $fairy->user?->village;

                return [
                    'id' => $fairy->id,
                    'name' => $fairy->name,
                    'level' => $fairy->level,
                    'specialty' => $fairy->specialty->value,
                    'home_name' => $home?->display_name,
                    'steps' => $home?->id === $village->id ? 0 : ($distances[$home?->id]['steps'] ?? null),
                ];
            }),
            'next_cursor' => $fairies->nextCursor()?->encode(),
        ]);
    }

    /** 同じ日時はID順、旧データの日時不明は末尾。途中で村人が増減しても続きから読める。 */
    private function page(HasMany $query, string $dateColumn): CursorPaginator
    {
        $encoded = request()->validate(['cursor' => ['nullable', 'string', 'max:512']])['cursor'] ?? null;
        $cursor = $encoded === null ? null : Cursor::fromEncoded($encoded);
        if ($encoded !== null) {
            $position = $cursor?->toArray();
            abort_unless(is_string($position['roster_date'] ?? null) && is_int($position['id'] ?? null)
                && $position['_pointsToNextItems'] === true, 422, '一覧の続きを取得できません。開き直してください。');
        }

        return $query->selectRaw("COALESCE($dateColumn, '9999-12-31 23:59:59') as roster_date")
            ->orderBy('roster_date')->orderBy('id')->cursorPaginate(50, cursor: $cursor);
    }
}
