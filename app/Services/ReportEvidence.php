<?php

namespace App\Services;

use App\Enums\ChatMessageType;
use App\Models\BossSortie;
use App\Models\ChatMessage;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ReportEvidence
{
    public function __construct(private NormalChat $normal) {}

    /** 発言者と閲覧範囲だけを確認し、通報のために原文を取得・複製しない。 */
    public function verify(User $viewer, User $subject, string $source, ?int $messageId): void
    {
        if ($source === 'profile') {
            return;
        }
        $allowed = $source === 'boss'
            ? $this->boss($viewer, $subject, $messageId)
            : $this->chat($viewer, $subject, $messageId);
        if (! $allowed) {
            // 発言が存在するかどうかや、第三者の個人チャットの宛先も知らせない。
            throw ValidationException::withMessages(['message_id' => '対象の発言を確認できません。']);
        }
    }

    private function chat(User $viewer, User $subject, int $id): bool
    {
        // 旧形式の発言は現在の「通常」に読み替えない。
        $line = ChatMessage::where('user_id', $subject->id)->whereIn('type', ChatMessageType::cases())->find($id, [
            'type', 'user_id', 'target_id', 'recipient_user_id',
        ]);
        if (! $line) {
            return false;
        }
        // 本人が受信した発言に限る。ミュートは受信表示の設定で、通報の妨げにはしない。
        return match ($line->type) {
            ChatMessageType::Global => true,
            ChatMessageType::VillageMember => $viewer->village_id !== null && (int) $line->target_id === (int) $viewer->village_id,
            ChatMessageType::Direct => (int) $line->recipient_user_id === $viewer->id,
            ChatMessageType::Normal => $this->normal->readableBy(ChatMessage::query(), $viewer->id)->whereKey($id)->exists(),
        };
    }

    private function boss(User $viewer, User $subject, int $id): bool
    {
        // 討伐チャットの参加条件と閉室時刻を適用。システム行や他の開催の発言を添付させない。
        $at = now()->timestamp;
        return DB::table('boss_messages as m')->join('boss_events as e', 'e.id', '=', 'm.event_id')
            ->where('m.id', $id)->where('m.user_id', $subject->id)
            ->whereIn('m.event_id', BossSortie::where('user_id', $viewer->id)->select('event_id'))
            ->where(fn ($q) => $q->where('e.ended_at', '>', $at - 21600)
                ->orWhere(fn ($open) => $open->whereNull('e.ended_at')->where('e.next_at', '>', $at)))
            ->exists();
    }
}
