<?php

namespace App\Http\Controllers\Api;

use App\Events\ChatRoomsChanged;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Notification;
use App\Events\ExperienceUpdated;
use App\Models\Village;
use App\Services\CharacterArrivals;
use App\Services\HuntingMastery;
use App\Services\HarvestCollection;
use App\Services\VillageFounding;
use App\Services\TravelBonuses;
use App\Services\VillageTerritory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VillageMembershipController extends Controller
{
    public function show(Request $request, Village $village): JsonResponse
    {
        CharacterArrivals::settle(destinationVillageId: $village->id);
        $village->loadCount(['residents', 'stationedCharacters']);
        // 名前のない村だけ、地形マスタから表示名を取得する。
        $details = [
            'id' => $village->id,
            'name' => $village->display_name,
            'flag_url' => $village->flagUrl(),
            'flag_version' => $village->flag_filename,
            'has_name' => $village->name !== null,
            'can_join' => $village->allowsInitialMembership(),
            'can_station' => $village->allowsStationing(),
            // 開村候補の照会は選択中の空き地1マスだけ。初回村選択の隣接判定を共用する。
            'can_found' => $request->user()->village_id !== null && $village->center_village_id === null
                && $village->is_developable === true
                && (VillageFounding::selection(Village::query()->whereKey($village->id))->first()['can_found'] ?? false),
            'naming_action' => $village->namingActionFor($request->user()),
            'name_version' => $village->name_changed_at?->timestamp ?? 0,
            'residents_count' => $village->residents_count,
            'stationed_characters_count' => $village->stationed_characters_count,
            'level' => $village->level,
        ] + VillageTerritory::details($village, $request->user()->village_id); // 狩場は選択したマスのまま、村長とボーナスは所属する村のものを表示する。

        // ワールドの村情報を開いたときだけ収穫枠を読む。初回入村の確認画面でもこのAPIを使う。
        if ($request->boolean('with_harvest_items')) {
            $terrainItems = $village->terrain_code === null ? collect() : HarvestCollection::terrainSlots($request->user()->id, $village->terrain_code);
            // 地形の7枠に続けて、妖精・現地で入手可能な村独自品を表示する。
            $details['harvest_items'] = $terrainItems->concat($village->allDropItemPreviews());
        }

        if ($request->boolean('with_stationed_preview')) {
            $details['stationed_preview'] = $village->stationedCharacters()
                ->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$request->user()->id])
                ->orderByRaw('CASE WHEN stationed_at IS NULL THEN 1 ELSE 0 END')
                ->orderBy('stationed_at')->orderBy('id')->limit(10)->get(['id', 'name', 'specialty', 'level']);
        }

        if ($request->boolean('with_hunting_mastery')) {
            $viewer = $request->user();
            // 所属村に戻るときも進入先の短縮は有効。狩場の表示条件は従来どおりに保つ。
            $mastery = HuntingMastery::forTarget($viewer->id, $viewer->village_id, $village->id);
            $details['hunting_mastery'] = $viewer->village_id !== null && $viewer->village_id !== $village->id ? $mastery : null;
            $terrain = VillageTerritory::bonusPercent($viewer->village_id, $village->terrain_code);
            $details['travel_bonus'] = [
                'terrain_percent' => $terrain,
                'reduction_bps' => TravelBonuses::reduction($terrain, $mastery['personal_bps'] + $mastery['village_bps']),
            ];
        }

        return response()->json($details)->header('Cache-Control', 'private, no-store');
    }

    /** 同じ地図から既存村と開村候補の両方を選べる。確認中は土地や所属を確保しない。 */
    public function selection(Village $village): JsonResponse
    {
        return response()->json(VillageFounding::preview($village));
    }

    public function found(Request $request, Village $village, InitialDataController $initialData): JsonResponse
    {
        // 確認内容を照合した後で開村し、従来の初回入村と同じデータで開始画面を進める。
        $input = $request->validate(['version' => ['required', 'string', 'size:64']], [
            'version.*' => '開村する土地をもう一度確認してください。',
        ]);
        VillageFounding::found($request->user(), $village, $input['version']);

        return $initialData($request);
    }

    public function join(Request $request, Village $village, InitialDataController $initialData): JsonResponse
    {
        DB::transaction(function () use ($request, $village): void {
            // 初回入村専用。二つのタブから別々の村を選んでも、先に確定した所属を守る。
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            if ($user->village_id === $village->id) {
                return; // 同じ村への再送は成功として扱う。
            }
            abort_if($user->village_id !== null, 409, 'すでに別の村に所属しています。');

            // 確認画面を開いた後の変更も反映し、保存完了まで地形と村の対応を保つ。
            $village = Village::query()->with(['terrain' => fn ($query) => $query->sharedLock()])
                ->lockForUpdate()->findOrFail($village->id);
            abort_unless($village->allowsInitialMembership(), 422, 'この村は入村できません');

            $user->enterVillage($village, now());
            $user->save();
            // 初回入村・初期化後の再入村も、本人の他端末で部屋一覧を引き直す。
            ChatRoomsChanged::notify($user->id);
        }, 3);

        // 最新の所属と所有妖精をまとめて返し、画面側で次の手順を判定する。
        return $initialData($request);
    }

    public function name(Request $request, Village $village, InitialDataController $initialData): JsonResponse
    {
        $input = $request->validate([
            'decision' => ['required', 'in:name,rename,skip'],
            'version' => ['required_if:decision,rename', 'nullable', 'integer', 'min:0'],
            'name' => ['exclude_if:decision,skip', 'required', 'string', 'max:32', 'regex:/\A[^\p{C}\p{Zl}\p{Zp}]+\z/u'],
        ], [
            'name.required' => '村の名前を入力してください。',
            'name.max' => '村の名前は32文字以内で入力してください。',
            'name.regex' => '村の名前には改行や制御文字を使用できません。',
        ]);
        $conflict = DB::transaction(function () use ($request, $village, $input): ?string {
            $user = User::lockForUpdate()->findOrFail($request->user()->id);
            if ($user->village_id !== $village->id) {
                return '所属村が変わりました。現在の所属村を確認してください。';
            }
            $target = Village::lockForUpdate()->findOrFail($village->id);
            if ($input['decision'] === 'skip') {
                if (!$user->village_naming_pending) {
                    return '初入村の案内は終了しました。';
                }
                $user->village_naming_pending = false;
                $user->save();
            } else {
                $previousName = $target->name;
                if (($input['decision'] === 'name' && $previousName !== null)
                    || ($input['decision'] === 'rename' && (int) $input['version'] !== ($target->name_changed_at?->timestamp ?? 0))) {
                    return '村名はすでに「'.$previousName.'」に決まりました。';
                }
                abort_unless($target->namingActionFor($user) === $input['decision'], 403, $previousName === null
                    ? '最初の村人が命名を選択中です。' : '改名には在籍30日と前回の命名・改名から14日の経過が必要です。');
                abort_if($input['name'] === $previousName, 422, '現在と異なる村名を入力してください。');
                $target->name = $input['name'];
                $target->name_changed_at = now();
                $target->save();
                if ($previousName === null) {
                    // 退会した初入村者が後日アカウントを復元しても、命名の案内を再開しない。
                    User::withTrashed()->where('village_id', $target->id)->where('village_naming_pending', true)
                        ->update(['village_naming_pending' => false]);
                }
                Notification::recordVillageName($target, $user, $previousName);
            }
            event(new ExperienceUpdated('progress.village.'.$target->id));
            return null;
        }, 3);

        $initial = $initialData($request);
        return $conflict === null ? $initial : response()->json([
            'message' => $conflict,
            'initial_data' => $initial->getData(true),
        ], 409)->header('Cache-Control', 'private, no-store');
    }
}
