<?php

namespace App\Services;

use App\Enums\ChatMessageType;
use App\Events\ChatReactionChanged;
use App\Models\ChatBan;
use App\Models\User;
use App\Services\Bosses\BossChat;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ChatReactions
{
    public const KINDS = ['like', 'thanks', 'cheer', 'laugh', 'wow', 'leaf'];

    /** IDだけを信用せず、履歴と同じ条件で発言・部屋への閲覧資格を判定。システム行は対象外。 */
    private static function readable(User $viewer, string $source): Builder
    {
        $query = DB::table($source === 'boss' ? 'boss_messages as m' : 'chat_messages as m')
            ->whereNotNull('m.user_id')
            ->whereNotExists(ChatMutes::matchingAuthor($viewer->id, 'm.user_id'));

        if ($source === 'boss') {
            return $query->whereIn('m.event_id', BossChat::readableEvents($viewer->id)->select('b.id'));
        }

        return $query->whereNull('m.deleted_at')->where(function (Builder $rooms) use ($viewer) {
            $rooms->where('m.type', ChatMessageType::Global->value)
                ->orWhere(fn ($q) => $q->where('m.type', ChatMessageType::Direct->value)
                    ->where(fn ($pair) => $pair->where('m.user_id', $viewer->id)->orWhere('m.recipient_user_id', $viewer->id)))
                ->orWhere(fn ($q) => $q->where('m.type', ChatMessageType::Normal->value)
                    ->whereNull('m.target_id')->whereIn('m.id', DB::table('chat_normal_readers')
                        ->where('user_id', $viewer->id)->select('message_id')));
            if ($viewer->village_id !== null) {
                $rooms->orWhere(fn ($q) => $q->where('m.type', ChatMessageType::VillageMember->value)
                    ->where('m.target_id', $viewer->village_id))
                    ->orWhere(fn ($q) => $q->where('m.type', ChatMessageType::Plaza->value)
                        ->whereIn('m.target_id', PlazaChat::readableIds($viewer->id)));
            }
        });
    }

    /** 画面に必要な行だけを一括集計。ミュート中・退会済みの人の反応と、反応した人の名簿は返さない。 */
    public static function summaries(User $viewer, string $source, array $ids): array
    {
        if (! $ids) {
            return [];
        }

        $table = $source === 'boss' ? 'boss_message_reactions' : 'chat_message_reactions';
        $rows = DB::table($table.' as r')->join('users as u', 'u.id', '=', 'r.user_id')
            ->whereNull('u.deleted_at')->whereIn('r.message_id', $ids)
            ->whereIn('r.message_id', self::readable($viewer, $source)->whereIn('m.id', $ids)->select('m.id'))
            ->whereNotExists(ChatMutes::matchingAuthor($viewer->id, 'r.user_id'))
            ->groupBy('r.message_id', 'r.reaction')
            ->selectRaw('r.message_id, r.reaction, COUNT(*) AS total, MAX(CASE WHEN r.user_id = ? THEN 1 ELSE 0 END) AS mine', [$viewer->id])
            ->get();
        $result = [];
        foreach ($rows as $row) {
            $id = $row->message_id;
            $result[$id] ??= ['counts' => [], 'mine' => null];
            $result[$id]['counts'][$row->reaction] = (int) $row->total;
            if ($row->mine) {
                $result[$id]['mine'] = $row->reaction;
            }
        }

        return $result;
    }

    /** 同じPUTを再送しても反転しない。解除は明示的なnullで指定する。 */
    public static function change(int $userId, string $source, int $messageId, ?string $reaction): array
    {
        $viewer = DB::transaction(function () use ($userId, $source, $messageId, $reaction): User {
            $viewer = User::query()->lockForUpdate()->findOrFail($userId);
            ChatBan::ensureCanSend($viewer);
            $line = self::readable($viewer, $source)->where('m.id', $messageId)->sharedLock()->first(
                $source === 'boss' ? ['m.id'] : ['m.id', 'm.type', 'm.target_id']
            );
            if (! $line) {
                throw ValidationException::withMessages(['message_id' => 'この発言にはリアクションできません。']);
            }
            if ($source === 'chat' && (int) $line->type === ChatMessageType::Plaza->value) {
                PlazaChat::ensureCanSend($viewer, (int) $line->target_id);
            }

            $table = $source === 'boss' ? 'boss_message_reactions' : 'chat_message_reactions';
            $key = ['message_id' => $messageId, 'user_id' => $userId];
            $own = DB::table($table)->where($key);
            $current = $own->lockForUpdate()->value('reaction');
            if ($reaction === $current) {
                return $viewer;
            }
            if ($reaction === null) {
                $own->delete();
            } elseif ($current === null) {
                DB::table($table)->insert($key + ['reaction' => $reaction]);
            } else {
                $own->update(['reaction' => $reaction]);
            }

            // 保存後に変更の合図だけを送る。キューの障害で確定済みの操作を繰り返さない。
            DB::afterCommit(static fn () => rescue(static fn () => event(new ChatReactionChanged($source, $messageId, $userId))));

            return $viewer;
        }, attempts: 3);

        return self::summaries($viewer, $source, [$messageId])[$messageId] ?? ['counts' => (object) [], 'mine' => null];
    }
}
