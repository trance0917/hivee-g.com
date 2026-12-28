<?php

namespace App\Services;

use App\Enums\ChatMessageType;
use App\Events\ChatRoomsChanged;
use App\Events\ExperienceUpdated;
use App\Models\Character;
use App\Models\Notification;
use App\Models\User;
use App\Models\Village;
use App\Services\Bosses\FairyHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** 村の寿命と、同じ場所の狩場・個人のプレイ履歴を分離する。 */
final class VillageDisbandment
{
    /** @return array{disbanded:int, failed:int} */
    public static function runDue(): array
    {
        // 期限の古い順に小分けし、失敗した1村が他村や次の収穫処理を止めないようにする。
        $ids = Village::where('disbands_at', '<=', now())->orderBy('disbands_at')->orderBy('id')->limit(100)->pluck('id');
        $disbanded = $failed = 0;
        foreach ($ids as $id) {
            try {
                $disbanded += (int) DB::transaction(fn () => self::disband($id), 5);
            } catch (\Throwable $error) {
                $failed++;
                report($error);
            }
        }

        return compact('disbanded', 'failed');
    }

    private static function disband(int $id): bool
    {
        // 入村・移籍と同じ中心行をロック。抽出後の再入村・再開村・別ワーカーの完了も再確認する。
        $center = Village::whereKey($id)->where('disbands_at', '<=', now())->lockForUpdate()->first();
        if (! $center) {
            return false;
        }
        if ($center->center_village_id !== $id || $center->residents()->lockForUpdate()->first(['id'])) {
            $center->update(['disbands_at' => null]);

            return false;
        }

        // 中心・周囲の対応と移動先が消える前に通知先を確保する。配信は廃村の確定後。
        ChatRoomsChanged::notify(...PlazaChat::stationOwners($id, disbanding: true));
        self::releaseFairies($id);
        // 退会時に所属村を解除しなかった旧アカウントも再開村した村に結び付けない。
        User::onlyTrashed()->where('village_id', $id)->update([
            'village_id' => null, 'village_joined_at' => null, 'village_naming_pending' => false,
        ]);
        // 出発時の補正値や個人報酬は残す。旧村への後日の加算と、同じ土地に開いた新村への混入を止める。
        DB::table('harvest_expedition_members')->where('home_id', $id)->update(['home_id' => null]);
        DB::table('boss_sorties')->where('home_id', $id)->update(['home_id' => null]);
        DB::table('village_hunting_masteries')->where('home_id', $id)->delete();
        DB::table('village_mastery_contributions')->where('home_id', $id)->delete();
        DB::table('spirit_tree_progress')->where('village_id', $id)->delete();
        DB::table('spirit_tree_events')->where('village_id', $id)->delete();
        // 村民限定の会話も交流広場も、同じマスで再開村したときに引き継がない。
        DB::table('chat_messages')->whereIn('type', [ChatMessageType::VillageMember, ChatMessageType::Plaza])
            ->where('target_id', $id)->delete();
        DB::table('notifications')->whereIn('notification_type', [Notification::TYPE_VILLAGE_NAME, Notification::TYPE_VILLAGE_LEVEL])
            ->where('related_id', $id)->delete();

        // H3セル、地形、狩場設定、他村から見たこのマスの理解度はそのままにする。
        Village::where('center_village_id', $id)->where('id', '<>', $id)->update(['center_village_id' => null]);
        $flag = $center->flag_filename;
        $center->update([
            'center_village_id' => null, 'mayor_user_id' => null, 'founded_at' => null, 'disbands_at' => null,
            'name' => null, 'name_changed_at' => null, 'has_had_residents' => false, 'flag_filename' => null,
            // 再開村したときに前の村の呼びかけを残さない。
            'recruitment_message' => null, 'recruitment_updated_at' => null,
            // 再開村後の村人には前の村の方針を引き継がない。
            'policy_message' => null, 'policy_updated_at' => null,
            'level' => 1, 'exp' => 0,
        ]);
        // ロールバック時は画像を残す。再開村後の旗を巻き込まないよう旧ファイルだけを指定する。
        if ($flag && basename($flag) === $flag && str_ends_with($flag, '.png')) {
            DB::afterCommit(fn () => Storage::disk('public')->delete("villages/{$id}/{$flag}"));
        }

        return true;
    }

    private static function releaseFairies(int $id): void
    {
        $fairies = Character::where('village_id', $id)->orWhere('destination_village_id', $id)
            ->orderBy('id')->lockForUpdate()->get();
        if ($fairies->isEmpty()) {
            return;
        }
        $owners = User::whereKey($fairies->pluck('user_id')->unique()->all())->whereNotNull('village_id')
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($fairies as $fairy) {
            $owner = $owners->get($fairy->user_id);
            if (! $owner) {
                continue;
            }
            if ($fairy->destination_village_id === $id) {
                // なくなった村へ向かっていた場合は、移動元へ戻す。移動元もなければ所属村へ。
                $fairy->destination_village_id = null;
                $fairy->arrives_at = null;
                $fairy->departed_at = null;
                $fairy->travel_path = null;
            } elseif ($fairy->destination_village_id || $fairy->harvest_expedition_id || $fairy->boss_sortie_id) {
                // 出発待ちを含めて経路・予約・報酬を維持し、既存の帰着・取消処理に委ねる。
                $fairy->station_lost = true;
                $fairy->save();
                continue;
            }
            if ($fairy->village_id === $id) {
                $fairy->station_lost = true;
            }
            self::restation($fairy, $owner);
        }
        foreach ($owners as $owner) {
            event(new ExperienceUpdated('progress.user.'.$owner->id));
        }
    }

    /** 待機中と出発待ちの取消で共用する。所有者と妖精をロック済みの取引内で呼ぶ。 */
    public static function restation(Character $fairy, User $owner): void
    {
        $now = now();
        FairyHealth::pause($fairy, $owner->village_id, $now->timestamp);
        if ($fairy->station_lost) {
            $fairy->village_id = $owner->village_id;
            $fairy->station_lost = false;
        }
        // 購入済みで未作成の枠は作成先だけを移す。
        if ($fairy->specialty !== null) {
            if ($fairy->village_id === $owner->village_id) {
                WarehouseStock::unload($owner->id, $fairy->id);
            }
            $fairy->stationed_at = $now;
            FairyHealth::resume($fairy, $now->timestamp);
        }
        $fairy->save();
    }
}
