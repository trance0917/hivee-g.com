<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Notification;
use App\Events\ExperienceUpdated;
use App\Models\Village;
use App\Services\CharacterArrivals;
use App\Services\HuntingMastery;
use App\Services\HarvestCollection;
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
            'naming_action' => $village->namingActionFor($request->user()),
            'name_version' => $village->name_changed_at?->timestamp ?? 0,
            'residents_count' => $village->residents_count,
            'stationed_characters_count' => $village->stationed_characters_count,
            'level' => $village->level,
        ];

        // ワールドの村情報を開いたときだけ収穫枠を読む。初回入村の確認画面でもこのAPIを使う。
        if ($request->boolean('with_harvest_items')) {
            $terrainItems = $village->terrain_code === null ? collect() : HarvestCollection::terrainSlots($request->user()->id, $village->terrain_code);
            $details['harvest_items'] = $terrainItems->concat($village->specialDropItemPreviews());
        }

        if ($request->boolean('with_stationed_preview')) {
            $details['stationed_preview'] = $village->stationedCharacters()
                ->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$request->user()->id])
                ->orderByRaw('CASE WHEN stationed_at IS NULL THEN 1 ELSE 0 END')
                ->orderBy('stationed_at')->orderBy('id')->limit(10)->get(['id', 'name', 'specialty', 'level']);
        }

        if ($request->boolean('with_hunting_mastery')) {
            $viewer = $request->user();
            $details['hunting_mastery'] = $viewer->village_id !== null && $viewer->village_id !== $village->id
                ? HuntingMastery::forTarget($viewer->id, $viewer->village_id, $village->id)
                : null;
        }

        return response()->json($details)->header('Cache-Control', 'private, no-store');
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
        });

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
