// 下書きは送信先ごとに独立させ、通常の範囲はサーバーに任せる。
import type { ChatKind } from './chatMessages';
export type ChatDestination = ChatKind;

export const CHAT_MESSAGE_LIMIT = 100;

// Laravel の max と同じく、本文を Unicode のコードポイント単位で数える。
export function chatMessageLength(input: string): number {
    return Array.from(input.trim()).length;
}

export type ChatRecipient = { id: number; name: string; text_id: string };

export type ComposerState = {
    destination: ChatDestination;
    recipient: ChatRecipient | null;
    roomId?: number;
    mentionId?: number;
    drafts: Record<string, string>;
};

export const initialComposer: ComposerState = { destination: 'village', recipient: null, drafts: {} };

type Action =
    | { type: 'select'; destination: ChatDestination }
    | { type: 'address'; recipient: ChatRecipient | null }
    | { type: 'edit'; text: string; key?: string }
    | { type: 'prune'; keys: ReadonlySet<string> }
    | { type: 'clear'; key: string };

// 個人宛はユーザー単位で保管する。同じ表示名でも下書きが混ざらない。
export function draftKey(state: ComposerState): string {
    if (state.destination === 'plaza' || state.destination === 'boss') return `${state.destination}:${state.roomId}`;
    return state.destination === 'direct' ? `direct:${state.recipient?.id ?? ''}` : state.destination;
}

export function chatComposerReducer(state: ComposerState, action: Action): ComposerState {
    switch (action.type) {
        case 'select': return { ...state, destination: action.destination };
        case 'address': return { ...state, destination: 'direct', recipient: action.recipient };
        case 'edit': return { ...state, drafts: { ...state.drafts, [action.key ?? draftKey(state)]: action.text } };
        // 最後の妖精が離れた広場や閉室した討伐の下書きを残さない。
        case 'prune': return {...state, drafts: Object.fromEntries(Object.entries(state.drafts)
            .filter(([key]) => !/^(plaza|boss):/.test(key) || action.keys.has(key)))};
        case 'clear': {
            const drafts = { ...state.drafts };
            delete drafts[action.key];
            return { ...state, drafts };
        }
    }
}

export function makeChatPayload(state: ComposerState) {
    const message = state.drafts[draftKey(state)]?.trim();
    if (!message) return null;
    const type = state.destination;
    // 所属を画面側で固定して照合する。送信直前に別端末で移籍しても宛先を変えない。
    if (type === 'village') return state.roomId ? {type, message, village_id:state.roomId,
        ...(state.mentionId ? {mention_user_id:state.mentionId} : {})} : null;
    if (type === 'plaza') return state.roomId ? {type, message, village_id:state.roomId} : null;
    if (type === 'boss') return state.roomId ? {type, message, event_id:state.roomId} : null;
    if (type !== 'direct') return { type, message };
    if (!state.recipient) return null;
    return { type, message, recipient_text_id: state.recipient.text_id, recipient_user_id: state.recipient.id };
}
