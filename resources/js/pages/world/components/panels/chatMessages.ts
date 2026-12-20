import type {Notice} from '../social/worldSocial';

/** 全チャットをひとつのタイムラインに表示。種類切替では再取得しない。 */
export type ChatKind = keyof typeof CHAT_TYPES;

export type ChatMessage = {
    id: number;
    type: number;
    // 村の発言だけに付く。旧形式の村の発言は所属を確認できないため表示しない。
    village_id?: number;
    user_id: number;
    sender_user_name: string | null;
    sender_user_text_id: string | null;
    sender_avatar_url?: string | null;
    recipient_user_id: number | null;
    recipient_user_name: string | null;
    recipient_user_text_id: string | null;
    recipient_avatar_url?: string | null;
    unread?: boolean;
    message: string;
    created_at: string | null;
};

// キューから配信後に移籍しても、届いた発言を別の村の履歴に混ぜない。
export function matchesChatVillage(message: Pick<ChatMessage, 'type' | 'village_id'>, villageId?: number | null) {
    return message.type !== 2 || (villageId != null && message.village_id === villageId);
}

// 操作案内はチャットと同じ時系列に積み、ヘルプは別の小窓に表示する。
export type TimelineItem =
    | {kind: 'guide'; id: number; text: string}
    | { kind: 'message'; message: ChatMessage }
    | { kind: 'notice'; notice: Notice };

// 発信者で除外し、自分から相手へ送った控えやシステム行は残す。設定取得前の本文は表示しない。
export function receivedTimeline(rows:readonly TimelineItem[], muted:ReadonlySet<number>, ready:boolean) {
    return rows.filter(item => item.kind !== 'message' || (ready && !muted.has(item.message.user_id)));
}

// 読むタブと送信先の並びを揃える。「すべて」は表示専用。
export const CHAT_TYPES = { village: '村', direct: '個人', global: '全体', normal: '通常' };

export function messageKind(type: number): ChatKind {
    switch (type) {
        case 2: return 'village';
        case 3: return 'global';
        case 4: return 'direct';
        default: return 'normal';
    }
}

// 通知や操作案内を除き、履歴と同じく発言IDで最新を決める。遅れて届いた投稿で表示を巻き戻さない。
export function latestChatMessage(timeline: readonly TimelineItem[]) {
    let latest: ChatMessage | undefined;
    for (const row of timeline) {
        if (row.kind === 'message' && (!latest || row.message.id > latest.id)) latest = row.message;
    }
    return latest;
}

// 展開時と縮小時で個人チャットの相手や送受信、通常の範囲を揃える。
export function chatByline(message: ChatMessage, userId?: number) {
    const kind = messageKind(message.type);
    const sender = message.sender_user_name || `ユーザー${message.user_id}`;
    // ウィスパーは送信者なら宛先、受信者なら送信元を表示する。
    const isSentDirect = kind === 'direct' && message.user_id === userId;
    const partner = isSentDirect
        ? message.recipient_user_name
            || (message.recipient_user_id !== null ? `ユーザー${message.recipient_user_id}` : '不明なユーザー')
        : sender;
    const label = kind === 'normal' ? '通常（現在地から半径5マス）'
        : kind === 'direct' ? (isSentDirect ? '個人 宛先' : '個人 受信') : CHAT_TYPES[kind];
    return { kind, partner, label, isSentDirect };
}
