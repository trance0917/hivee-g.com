import axios from 'axios';
import { useContext, useEffect, useRef, useState, type FormEvent } from 'react';
import { PanelLoadingScope } from '@/stores/useApiLoading';
import type { ChatRecipient } from './chatComposer';
import { chatError } from './chatError';

export default function ChatRecipientLookup({ onSelect }: { onSelect: (user: ChatRecipient) => void }) {
    const loadingScope = useContext(PanelLoadingScope);
    const [textId, setTextId] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const pending = useRef<AbortController | null>(null);

    // 送り先を切り替えた後に古い照会結果が届いても、個人宛に戻さない。
    useEffect(() => () => pending.current?.abort(), []);

    async function find(event: FormEvent) {
        event.preventDefault();
        if (pending.current || !textId.trim()) return;
        const controller = new AbortController();
        pending.current = controller;
        setBusy(true);
        setError('');
        try {
            const { data } = await axios.get<{ recipient: ChatRecipient }>('/api/chat/recipient', {
                params: { text_id: textId.trim() }, loadingScope, signal: controller.signal,
            });
            if (!controller.signal.aborted) onSelect(data.recipient);
        } catch (err) {
            if (!controller.signal.aborted) setError(chatError(err));
        } finally {
            pending.current = null;
            if (!controller.signal.aborted) setBusy(false);
        }
    }

    return (
        <form onSubmit={find} className="flex flex-wrap items-center gap-1 px-2 pt-1 text-[13px]">
            {/* 候補一覧に重ねてスマホのキーボードを出さず、検索したいときだけ入力する。 */}
            <input aria-label="相手の公開ID" placeholder="相手の公開ID" value={textId}
                autoCapitalize="none" autoComplete="off" spellCheck={false} disabled={busy}
                onChange={(event) => { setTextId(event.target.value); setError(''); }}
                className="min-w-0 flex-1 rounded border border-slate-300 bg-white/70 px-2 py-1" />
            <button type="submit" disabled={busy || !textId.trim()}
                className="rounded border border-amber-300 bg-amber-50 px-2 py-1 disabled:opacity-50">宛先を確認</button>
            {error && <p role="alert" className="basis-full text-red-600">{error}</p>}
        </form>
    );
}
