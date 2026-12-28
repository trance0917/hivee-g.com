<?php

namespace App\Services;

use App\Enums\ChatMessageType;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\Bosses\BossChat;
use Illuminate\Support\Facades\DB;

/** 未読判定と既読更新で、本人が受信できる発言だけを参照する。 */
final class ChatRoomState
{
    private static function world(int $userId)
    {
        return ChatMessage::query()->where('user_id', '<>', $userId)
            ->whereNotExists(ChatMutes::matchingAuthor($userId));
    }

    private static function raids(int $userId)
    {
        // 自分の発言や自動の終了案内では未読にしない。
        return BossChat::messages($userId)->where('m.user_id', '<>', $userId);
    }

    /** 部屋数に応じた個別問い合わせを避け、種別ごとに最新他者発言を集約する。 */
    public static function status(User $user, array $plazas, array $bosses): array
    {
        $latest = [];
        $targets = [];
        if ($user->village_id) {
            $targets['village:'.$user->village_id] = true;
            $latest['village:'.$user->village_id] = (int) self::world($user->id)
                ->where('type', ChatMessageType::VillageMember->value)->where('target_id', $user->village_id)->max('id');
        }
        foreach ($plazas as $plaza) {
            $targets['plaza:'.$plaza['village_id']] = true;
        }
        foreach ($bosses as $boss) {
            $targets['boss:'.$boss['id']] = true;
        }
        if ($plazas) {
            $posts = self::world($user->id)->where('type', ChatMessageType::Plaza->value)
                ->whereIn('target_id', array_column($plazas, 'village_id'))->groupBy('target_id')
                ->selectRaw('target_id, MAX(id) as latest')->toBase()->get();
            foreach ($posts as $row) {
                $latest['plaza:'.$row->target_id] = (int) $row->latest;
            }
        }
        if ($bosses) {
            $posts = self::raids($user->id)->whereIn('m.event_id', array_column($bosses, 'id'))
                ->groupBy('m.event_id')->selectRaw('m.event_id, MAX(m.id) as latest')->get();
            foreach ($posts as $row) {
                $latest['boss:'.$row->event_id] = (int) $row->latest;
            }
        }
        $reads = DB::table('chat_room_reads')->where('user_id', $user->id)
            ->whereIn('room', array_keys($targets))->pluck('message_id', 'room')->all();

        return ['latest' => (object) $latest, 'reads' => (object) $reads];
    }

    /** 別端末の古い既読報告が遅れても進捗を巻き戻さない。 */
    public static function acknowledge(int $owner, string $key, int $id): int
    {
        return DB::transaction(function () use ($owner, $key, $id) {
            $user = User::lockForUpdate()->findOrFail($owner);
            [$kind, $room] = explode(':', $key);
            $allowed = match ($kind) {
                'village' => (string) $user->village_id === $room && self::world($owner)
                    ->where('type', ChatMessageType::VillageMember->value)->where('target_id', $room)->whereKey($id)->exists(),
                'plaza' => self::world($owner)->where('type', ChatMessageType::Plaza->value)
                    ->whereIn('target_id', PlazaChat::readableIds($owner))->where('target_id', $room)->whereKey($id)->exists(),
                'boss' => self::raids($owner)->where('m.event_id', $room)->where('m.id', $id)->exists(),
            };
            abort_unless($allowed, 403);
            $where = ['user_id' => $owner, 'room' => $key];
            $last = (int) DB::table('chat_room_reads')->where($where)->value('message_id');
            if ($last < $id) {
                DB::table('chat_room_reads')->updateOrInsert($where, ['message_id' => $id]);
            }

            return max($last, $id);
        }, attempts: 3);
    }

    public static function preferences(int $owner): ?array
    {
        $json = DB::table('chat_display_preferences')->where('user_id', $owner)->value('hidden');

        return $json === null ? null : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    // 初回だけ既存ブラウザの設定を移行。以後は一室ずつ変更し、他端末の別の操作を上書きしない。
    public static function savePreferences(int $owner, array $data): array
    {
        return DB::transaction(function () use ($owner, $data) {
            User::lockForUpdate()->findOrFail($owner);
            $hidden = self::preferences($owner);
            if (isset($data['initial'])) {
                if ($hidden !== null) {
                    return $hidden;
                }
                $hidden = $data['initial'];
            } else {
                $hidden = array_diff($hidden ?? ['global', 'normal'], [$data['room']]);
                if ($data['hidden']) {
                    $hidden[] = $data['room'];
                }
            }
            $hidden = array_values(array_unique($hidden));
            abort_if(count($hidden) > 200, 422, '非表示にできる部屋は200件までです。');
            DB::table('chat_display_preferences')->updateOrInsert(['user_id' => $owner], [
                'hidden' => json_encode($hidden, JSON_THROW_ON_ERROR),
            ]);

            return $hidden;
        }, attempts: 3);
    }
}
