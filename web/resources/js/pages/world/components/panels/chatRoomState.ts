import type { ChatRecipient } from './chatComposer';
import { BOSS_LINE, CHAT_TYPES, messageKind, replaceChatHistory, type ChatKind, type ChatMessage, type TimelineItem } from './chatMessages.ts';

export const OPEN_BOSS_CHAT = 'world:open-boss-chat';
export type ChatTab = 'all' | 'village' | 'plaza' | 'boss' | 'direct' | 'public';
export type Room = {
    key: string; kind: ChatKind; name: string; scope: string; to: string; id?: number;
    recipient?: ChatRecipient; busy?: boolean; nextAt?:number; unread?:boolean;
};
export type BossLine = {id:number; user_id:number|null; body:string; name:string|null; sent_at:number};
export type BossPost = BossLine & {event_id:number; until?:number|null};
export type RoomDirectory = {
    now: number; user_id:number; village_id: number | null; receivedAt?:number;
    hidden:string[] | null; latest:Record<string,number>; reads:Record<string,number>;
    plazas: {village_id:number; name:string; is_home:boolean; stationed_count:number}[];
    bosses: {id:number; name:string; place:string; next:number|null; until:number|null}[];
    boss_messages: BossPost[];
};

// 一つのタブの中に複数の部屋を置く。表示名が同じでも必ず村・開催・相手のIDで区別する。
export function roomTab(kind: ChatKind): Exclude<ChatTab, 'all'> {
    return kind === 'normal' || kind === 'global' ? 'public' : kind;
}

export function roomKey(message: ChatMessage, owner?: number) {
    switch (message.type) {
        case 4: return `direct:${message.user_id === owner ? message.recipient_user_id : message.user_id}`;
        case 9: return `plaza:${message.village_id}`;
        case BOSS_LINE: return `boss:${message.event_id}`;
        default: return messageKind(message.type);
    }
}

// boss_messages と chat_messages が同じIDを持てるため、画面内だけ討伐のIDを負数にする。
export function bossMessage(line: BossLine, eventId: number): ChatMessage {
    return {
        type:BOSS_LINE, id:-line.id, event_id:eventId, message:line.body,
        created_at:new Date(line.sent_at * 1000).toISOString(),
        user_id:line.user_id ?? 0, sender_user_name:line.name, sender_user_text_id:null,
        recipient_user_id:null, recipient_user_name:null, recipient_user_text_id:null,
    };
}

export function directPartner(message: ChatMessage, owner?: number): ChatRecipient | undefined {
    if (message.type !== 4 || !owner) return;
    const sent = message.user_id === owner;
    const id = sent ? message.recipient_user_id : message.user_id;
    const text_id = sent ? message.recipient_user_text_id : message.sender_user_text_id;
    if (!id || id === owner || (!sent && message.recipient_user_id !== owner)) return;
    return {id, name:(sent ? message.recipient_user_name : message.sender_user_name) || `ユーザー${id}`, text_id:text_id ?? ''};
}

export function personalRoom(recipient: ChatRecipient): Room {
    return {key:`direct:${recipient.id}`, kind:'direct', name:recipient.name, id:recipient.id, recipient,
        scope:recipient.text_id ? `@${recipient.text_id} · ふたりだけ` : '履歴のみ', to:`${recipient.name}さんだけ`};
}

export function roomsFor(home: string | null, directory: RoomDirectory | undefined, partners: ChatRecipient[], loggedIn:boolean,
    when:(time:number)=>string): Room[] {
    const rooms: Room[] = [];
    if (home) rooms.push({key:'village', kind:'village', name:home, scope:'村民限定', to:home+'の村民'});
    for (const p of directory?.plazas ?? []) {
        const stay = p.is_home ? '自分の所属村' : `妖精${p.stationed_count}体が駐屯中`;
        rooms.push({key:`plaza:${p.village_id}`, kind:'plaza', id:p.village_id, name:p.name,
            scope:`村民と訪問者 · ${stay}`, to:p.name+'の交流広場'});
    }
    if (directory) for (const b of directory.bosses) {
        if (b.until && b.until <= directory.now) continue;
        const busy = !b.until && (!b.next || b.next <= directory.now);
        const status = b.until ? when(b.until)+'に閉室' : busy || !b.next ? '戦闘結果を集計中' : '次の戦闘 '+when(b.next);
        // サーバー時計からの差を受信時に一度だけ補正する。再描画しても残り時間を戻さない。
        const nextAt = !busy && !b.until && b.next ? (directory.receivedAt ?? Date.now()) + (b.next-directory.now)*1000 : undefined;
        rooms.push({key:`boss:${b.id}`, kind:'boss', id:b.id, name:`${b.name} · ${b.place}`, busy, nextAt,
            scope:`参加者限定 · ${status}`, to:`${b.name}討伐隊（${b.place}）`});
    }
    rooms.push(...partners.map(personalRoom));
    rooms.push({key:'global', kind:'global', name:'全体', scope:'ワールドの全員に公開', to:'ワールド全体'});
    if (loggedIn) rooms.push({key:'normal', kind:'normal', name:'近く（通常）', scope:'現在地から半径5マス以内', to:'近くの人（通常）'});
    return rooms;
}

// 村民限定の既読位置は移籍先に引き継がない。交流・討伐も参加できる部屋だけを数える。
export function readKey(key:string, village?:number) {
    return key === 'village' && village ? 'village:'+village : key;
}

export function markUnread(rooms:Room[], rows:TimelineItem[], directory:RoomDirectory|undefined,
    owner:number|undefined, acknowledged:Record<string,number>) {
    const latest = {...directory?.latest};
    for (const row of rows) {
        if (row.kind !== 'message' || !row.message.user_id || row.message.user_id === owner) continue;
        const key = readKey(roomKey(row.message,owner),directory?.village_id ?? undefined);
        latest[key] = Math.max(latest[key] ?? 0, Math.abs(row.message.id));
    }
    return rooms.map(room=>{
        if (!['village','plaza','boss'].includes(room.kind) || room.busy) return room;
        const key = readKey(room.key,directory?.village_id ?? undefined);
        return {...room,unread: (latest[key] ?? 0) > Math.max(acknowledged[key] ?? 0,directory?.reads?.[key] ?? 0)};
    });
}

export function roomLabel(room: Room) {
    return room.kind === 'direct' ? '個人' : (roomTab(room.kind) === 'public' ? '公開' : CHAT_TYPES[room.kind])+' · '+room.name;
}

// 非表示設定は「すべて」と縮小にだけ適用する。参加が失効した部屋はどの画面にも残さない。
export function roomTimeline(rows: TimelineItem[], owner: number | undefined, rooms: ReadonlyMap<string, Room>,
    hidden: ReadonlySet<string>, selected?: Room) {
    return rows.filter(row => {
        if (row.kind !== 'message') return true;
        const key = roomKey(row.message, owner);
        const room = rooms.get(key);
        return room && !room.busy && (selected ? selected.key === key : !hidden.has(key));
    });
}

// 通常履歴と討伐履歴は別API。非表示の発言でそれぞれの最新50件が埋まらないよう取得前に絞る。
export function hiddenParams(keys:ReadonlySet<string>) {
    const all = [...keys];
    const chat = all.filter(key=>/^(global|normal|village|(?:direct|plaza):[1-9]\d{0,18})$/.test(key));
    const bosses = all.filter(key=>/^boss:[1-9]\d{0,18}$/.test(key)).map(key=>key.slice(5));
    return {chat:chat.slice(-200).join(',') || undefined, bosses:bosses.slice(-200).join(',') || undefined};
}

// 個別の過去ログは横断表示の50件とは別に維持し、配信が先着した行は一度だけ描画する。
export function mergeRaidHistory(rows:TimelineItem[], lines:ChatMessage[], muted:ReadonlySet<number>) {
    return replaceChatHistory(rows, 'boss', lines.filter(m=>!muted.has(m.user_id)), new Set(), ()=>false, false);
}
