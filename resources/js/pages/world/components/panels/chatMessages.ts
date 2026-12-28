import type {Notice} from '../social/worldSocial';
import type {ActiveBoss} from '../bosses/state';

/** タブの履歴は切替ごとに取得し、リアルタイム配信と同じ時系列にまとめる。 */
export type ChatKind = keyof typeof CHAT_TYPES;
export const HISTORY_LIMIT = 50;

export type ChatMessage = {
    id: number;
    type: number;
    // 村・交流の発言に付く。旧形式の村の発言は所属を確認できないため表示しない。
    village_id?: number;
    // 村民全員が見られる呼びかけ。個人チャットの受信者とは分ける。
    mention?: {id:number;name:string};
    event_id?: number;
    user_id: number;
    sender_user_name: string | null;
    sender_user_text_id: string | null;
    sender_avatar_url?: string | null;
    recipient_user_id: number | null;
    recipient_user_name: string | null;
    recipient_user_text_id: string | null;
    recipient_avatar_url?: string | null;
    message: string;
    created_at: string | null;
};

// キューから配信後に移籍しても、届いた発言を別の村の履歴に混ぜない。
export function matchesChatVillage(message: Pick<ChatMessage, 'type' | 'village_id'>, villageId?: number | null) {
    return message.type !== 2 || (villageId != null && message.village_id === villageId);
}

// 出現のお知らせから移動できるのは地図まで。派遣用の署名や送信先は持たない。
export type BossAppearance = Pick<ActiveBoss, 'id'|'name'|'place'|'hex'|'lat'|'lng'>;

// 操作案内はチャットと同じ時系列に積み、ヘルプは別の小窓に表示する。
export type TimelineItem =
    | {kind: 'guide'; id: number; text: string}
    | {kind: 'boss'; boss: BossAppearance}
    | { kind: 'message'; message: ChatMessage }
    | { kind: 'notice'; notice: Notice };

// キューの再送や接続の切替時も同じ開催を二重に表示しない。
export function addBossAppearance(rows: TimelineItem[], boss: BossAppearance): TimelineItem[] {
    return rows.some(row => row.kind === 'boss' && row.boss.id === boss.id)
        ? rows : trimTimeline([...rows, {kind: 'boss', boss}]);
}

// 縮小時にも出現に気づけるようにし、その後の会話が届いたら通常のプレビューに戻す。
export function latestBossAppearance(rows: readonly TimelineItem[]) {
    const last = rows.findLast(row => row.kind === 'message' || row.kind === 'boss');
    return last?.kind === 'boss' ? last.boss : undefined;
}

// 発信者で除外し、自分から相手へ送った控えやシステム行は残す。設定取得前の本文は表示しない。
export function receivedTimeline(rows:readonly TimelineItem[], muted:ReadonlySet<number>, ready:boolean) {
    return rows.filter(item => item.kind !== 'message' || (ready && !muted.has(item.message.user_id)));
}

// 読むタブと送信先の並びを揃える。「すべて」は表示専用。
export const CHAT_TYPES = { village: '村', plaza: '交流', boss: '討伐', direct: '個人', global: '全体', normal: '通常' };
// 討伐は別テーブル。旧区分5〜8と重ならない画面内専用の区分を使う。
export const BOSS_LINE = -1;

export function messageKind(type: number): ChatKind {
    switch (type) {
        case 2: return 'village';
        case 3: return 'global';
        case 4: return 'direct';
        case 9: return 'plaza';
        case BOSS_LINE: return 'boss';
        default: return 'normal';
    }
}

// 案内・通知は発言の枠に含めない。他の種類に投稿が集中しても表示中の50件を押し出さない。
export function trimTimeline(rows: TimelineItem[]) {
    const counts = new Map<string, number>();
    return rows.slice().reverse().filter(row => {
        const key = row.kind !== 'message' ? 'system'
            : row.message.type === 9 ? `plaza:${row.message.village_id}`
            : row.message.type === BOSS_LINE ? `boss:${row.message.event_id}`
            // 相手別の履歴を開いている間に、別の相手からの新着で先頭行を押し出さない。
            : row.message.type === 4 ? 'direct:'+ [row.message.user_id,row.message.recipient_user_id].sort().join(':')
            : messageKind(row.message.type);
        const count = (counts.get(key) ?? 0) + 1;
        counts.set(key, count);
        return count <= HISTORY_LIMIT;
    }).reverse();
}

export function tabTimeline(rows: readonly TimelineItem[], filter: ChatKind | null) {
    let remaining = HISTORY_LIMIT;
    return rows.slice().reverse().filter(row => row.kind !== 'message'
        || ((!filter || messageKind(row.message.type) === filter) && remaining-- > 0)).reverse();
}

// 討伐と通常の連番は比較できないので、時刻、同秒なら発言元と元の連番で順番を固定する。
export function compareMessages(a: ChatMessage, b: ChatMessage) {
    const time = Date.parse(a.created_at ?? '') - Date.parse(b.created_at ?? '');
    return time || (a.id < 0 && b.id < 0 ? b.id - a.id : a.id - b.id);
}

// 切替前の同じ部屋の履歴はサーバーの結果で置き換える。通信中に届いた行は消さない。
export function replaceChatHistory(rows: TimelineItem[], filter: ChatKind | null, history: ChatMessage[], duringFetch: ReadonlySet<number>,
    replace = (message: ChatMessage) => !filter || messageKind(message.type) === filter, trim = true) {
    const messages = new Map(history.map(message => [message.id, message]));
    // 一時案内は受信時の直前の発言に続け、タブを押すたびに末尾へ移動させない。
    let after = history.at(-1);
    const local: {after: ChatMessage | undefined; row: TimelineItem}[] = [];
    for (const row of rows) {
        if (row.kind !== 'message') {
            local.push({after, row});
            continue;
        }
        after = row.message;
        if (duringFetch.has(after.id) || !replace(after)) {
            messages.set(after.id, after);
        }
    }
    const merged: TimelineItem[] = [];
    let index = 0;
    for (const message of [...messages.values()].sort(compareMessages)) {
        while (index < local.length && (!local[index].after || compareMessages(local[index].after!, message) < 0)) merged.push(local[index++].row);
        merged.push({kind:'message', message});
    }
    merged.push(...local.slice(index).map(item => item.row));
    // 討伐の「前の発言」で読み込んだ分は、横断履歴の上限を適用せず保持する。
    return trim ? trimTimeline(merged) : merged;
}

// 縮小と「すべて」のどちらも本文を伏せ、相手の部屋を開くまで未読のままにする。
export function previewText(message: ChatMessage) {
    return message.type === 4 ? '個人メッセージを見る' : message.message;
}

// 通知や操作案内を除き、履歴と同じ順で最新を決める。遅れて届いた投稿で表示を巻き戻さない。
export function latestChatMessage(timeline: readonly TimelineItem[]) {
    let latest: ChatMessage | undefined;
    for (const row of timeline) {
        if (row.kind === 'message' && (!latest || compareMessages(row.message, latest) > 0)) latest = row.message;
    }
    return latest;
}

// 展開時と縮小時で個人チャットの相手や送受信、通常の範囲を揃える。
export function chatByline(message: ChatMessage, userId?: number) {
    const kind = messageKind(message.type);
    const sender = message.type === BOSS_LINE && !message.user_id ? 'システム'
        : message.sender_user_name || `ユーザー${message.user_id}`;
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
