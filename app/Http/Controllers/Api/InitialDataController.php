<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Character;
use App\Models\User;
use App\Services\CharacterArrivals;
use App\Services\CharacterBag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InitialDataController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        // 発言・所属村の主体はユーザー。操作中の単一妖精という概念はなくす。
        $user = User::select(['id', 'text_id', 'village_id', 'village_naming_pending', 'name', 'avatar', 'bio', 'name_changed_at', 'text_id_changed_at', 'audio_preferences'])
            // 地図の初期位置にはユーザーの所属村の座標を使う。入村直後にも同じ形式で返す。
            // 強調するセルは座標から推測せず、所属村のH3 IDで特定する。
            ->with(['village:id,hex_id,name,name_changed_at,terrain_code,latitude,longitude,level,exp', 'village.terrain:code,name'])
            ->selectAccessor(['avatar_url'])
            ->addSelect('village_journey')
            ->find($request->user()?->id)
            ?->makeHidden(['avatar'])
            ->append('profile_setup_required');

        if ($user) {
            // プロフィール設定を再度開いたときに保存済みの文章を復元する。
            // 初回ログインでは音の選択が済むまでNULLを返す。入村や妖精作成後にも本人の選択を維持する。
            $user->makeVisible(['bio', 'audio_preferences']);
            // 本人に進行中の経路だけを返す。到着後や村民手帳には残さない。
            $user->village_journey = $user->activeJourney();
            $user->makeVisible('village_journey');
            $user->makeHidden(['name_changed_at', 'text_id_changed_at']);
            $user->setAttribute('has_custom_avatar', (bool) $user->avatar);
            foreach (array_keys(User::PROFILE_CHANGE_DAYS) as $field) {
                $user->setAttribute($field.'_change_available_at', $user->nextProfileChangeAt($field)?->toISOString());
            }
        }


        // 村選択と同じ表示名を返す。地形のリレーションはアクセサでの計算に使う。
        $user?->village?->append(['display_name', 'exp_progress_percent'])
            ->makeHidden(['name', 'terrain_code', 'terrain']);
        if ($user) {
            CharacterArrivals::settle($user->id);
        }
        $characters = $user
            ? Character::query()
                ->where('user_id', $user->id)
                // 地図に使う滞在先は妖精ごとに取得する。ユーザーの所属村とは別の座標になる。
                ->with('stayVillage:id,hex_id,latitude,longitude')
                ->with(['destinationVillage:id,hex_id,name,terrain_code', 'destinationVillage.terrain:code,name'])
                ->orderBy('slot')
                ->select(['id', 'user_id', 'slot', 'village_id', 'name', 'specialty', 'avatar', 'level', 'exp',
                    'destination_village_id', 'departed_at', 'arrives_at', 'travel_path'])
                ->selectRaw('(exists (select 1 from character_items where character_id = characters.id and quantity > 0)
                    or exists (select 1 from equipment_instances where carrier_id = characters.id)) as has_bag_items')
                ->withCasts(['has_bag_items' => 'boolean'])
                ->get()
                // 妖精ごとの任意画像。未設定なら系統別の既定画像に戻せるようURLをnullで返す。
                ->append(['exp_progress_percent', 'avatar_url'])
            : collect();
        // 選択待ちの枠だけを別に返す。ゲームで使う妖精一覧に未確定の名前や系統を流さない。
        $pending = $characters->first(fn (Character $fairy) => $fairy->specialty === null);
        $characters = $characters->whereNotNull('specialty')->values();
        // ゲストの空コレクションは除き、メニューを開く前に満杯判定を渡す。
        if ($characters->isNotEmpty()) {
            app(CharacterBag::class)->appendMenuStatus($characters);
        }
        foreach ($characters as $character) {
            // 旧データを含め公開する travel_path は常にマス列とし、時間配分だけ別に渡す。
            $travel = $character->travel_path;
            if (isset($travel['path'])) {
                $character->travel_path = $travel['path'];
                $character->setAttribute('travel_offsets', $travel['offsets']);
            }
            $character->destinationVillage?->append('display_name')->makeHidden(['terrain', 'terrain_code']);
        }

        return response()->json([
            'user' => $user,
            'pending_character' => $pending?->only('id', 'slot'),
            'characters' => $characters,
        ])->header('Cache-Control', 'private, no-store');
    }
}
