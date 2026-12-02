export type ChatDestination = 'village' | 'global' | 'direct' | 'shout_3' | 'shout_6';

export const CHAT_MESSAGE_LIMIT = 100;

// Laravel の max と同じく、本文を Unicode のコードポイント単位で数える。
export function chatMessageLength(input: string): number {
    return Array.from(input.trim()).length;
}

export function isShoutDestination(destination: ChatDestination): boolean {
    return destination === 'shout_3' || destination === 'shout_6';
}
export type ChatRecipient = { id: number; name: string; text_id: string };

export type ComposerState = {
    destination: ChatDestination;
    recipient: ChatRecipient | null;
    drafts: Record<string, string>;
};

export const initialComposer: ComposerState = { destination: 'village', recipient: null, drafts: {} };

type Action =
    | { type: 'select'; destination: ChatDestination }
    | { type: 'address'; recipient: ChatRecipient | null }
    | { type: 'edit'; text: string }
    | { type: 'clear'; key: string };

// 個人宛はユーザー単位で保管する。同じ表示名でも下書きが混ざらない。
export function draftKey(state: ComposerState): string {
    return state.destination === 'direct' ? `direct:${state.recipient?.id ?? ''}` : state.destination;
}

export function chatComposerReducer(state: ComposerState, action: Action): ComposerState {
    switch (action.type) {
        case 'select': return { ...state, destination: action.destination };
        case 'address': return { ...state, destination: 'direct', recipient: action.recipient };
        case 'edit': return { ...state, drafts: { ...state.drafts, [draftKey(state)]: action.text } };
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
    if (type !== 'direct') return { type, message };
    if (!state.recipient) return null;
    return { type, message, recipient_text_id: state.recipient.text_id, recipient_user_id: state.recipient.id };
}
