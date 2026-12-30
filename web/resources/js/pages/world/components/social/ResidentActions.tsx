import axios from 'axios';
import {useEffect, useId, useRef, useState, type FormEvent} from 'react';
import SocialDialog from './SocialDialog';
import type {Member} from './ResidentAvatar';
import {useUserModeration, type ReportTarget} from './userModeration';

const reasons = {
    abuse: '暴言・誹謗中傷',
    spam: '迷惑行為・連続投稿',
    profile: '不適切な名前・画像・自己紹介',
    solicitation: '出会い目的・勧誘',
    cheating: '不正行為',
    other: 'その他',
} as const;
const actionClass = 'flex min-h-10 w-full items-center gap-2 rounded px-3 py-2 text-sm hover:bg-amber-100/60 disabled:opacity-60';
type Subject = {viewer:number; id:number};

// 通報完了後も自動でミュートせず、希望した人だけが手帳と同じ操作で設定できる。
function MuteAction({viewer, id, done}: Subject & {done?:()=>void}) {
    const {ownerId, ready, muted, busy, error, refresh, loading, setMuted} = useUserModeration();
    const [failed, setFailed] = useState(false);
    if (ownerId !== viewer || !ready) {
        return ownerId === viewer && error
            ? <p className="px-3 py-2 text-xs" role="alert">{error} <button type="button" className="underline" disabled={loading} onClick={() => void refresh()}>再読み込み</button></p>
            : <p className="px-3 py-2 text-xs" role="status">ミュート設定を確認中…</p>;
    }
    const active = muted.has(id);
    if (!done && active) return <p role="status" className="px-3 py-2 text-[#60482e]">ミュート中です。</p>;
    async function toggle() {
        setFailed(false);
        try { await setMuted(id, !active); done?.(); }
        catch { setFailed(true); }
    }
    return <>
        <button type="button" disabled={busy.has(id)} onClick={toggle} className={actionClass + ' text-[#60482e]'}>
            <svg aria-hidden="true" className="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round">
                <path d="M3 9h4l6-5v16l-6-5H3z"/>
                <path d={active ? 'M16.5 8a6 6 0 0 1 0 8M19 5a10 10 0 0 1 0 14' : 'm16 9 6 6m0-6-6 6'}/>
            </svg>
            {busy.has(id) ? '変更中…' : active ? 'ミュートを解除' : 'ミュートする'}
        </button>
        {failed && <p role="alert" className="px-3 pb-2 text-xs text-red-800">ミュート設定を変更できませんでした。</p>}
    </>;
}

export default function ResidentActions({viewer, id, report}: Subject & {report:()=>void}) {
    const [open, setOpen] = useState(false);
    const muted = useUserModeration(s => s.ownerId === viewer && s.ready && s.muted.has(id));
    const container = useRef<HTMLDivElement>(null);
    const trigger = useRef<HTMLButtonElement>(null);
    const menuId = useId();
    function dismiss() {
        setOpen(false);
        trigger.current?.focus();
    }
    useEffect(() => {
        if (!open) return;
        // 手帳を開いたまま、欄外のタップやキーボードの移動でメニューだけを閉じる。
        function outside(event: Event) {
            if (event.target instanceof Node && !container.current?.contains(event.target)) setOpen(false);
        }
        document.addEventListener('pointerdown', outside);
        document.addEventListener('focusin', outside);
        return () => {
            document.removeEventListener('pointerdown', outside);
            document.removeEventListener('focusin', outside);
        };
    }, [open]);
    return <div ref={container} className="relative mr-8 flex shrink-0 items-center gap-1 text-[#705334]"
        onKeyDown={event => {
            if (open && event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); dismiss(); }
        }}>
        <span role="status" className="text-xs">{muted && 'ミュート中'}</span>
        <button ref={trigger} type="button" aria-expanded={open} aria-controls={open ? menuId : undefined}
            aria-label="ミュート・通報" title="ミュート・通報" onClick={() => setOpen(!open)}
            className="grid h-7 w-9 place-items-center rounded hover:bg-amber-100/60 aria-expanded:bg-amber-100/70 pointer-coarse:h-10">
            <svg aria-hidden="true" viewBox="0 0 24 24" className="size-5" fill="currentColor">
                <circle cx="4" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="20" cy="12" r="2"/>
            </svg>
        </button>
        {open && <div id={menuId} className="absolute right-0 top-full z-20 mt-1 w-44 rounded border border-[#ccb481] bg-[#fffdf4] p-1 shadow-lg">
            <MuteAction viewer={viewer} id={id} done={dismiss}/>
            <div className="mx-2 border-t border-[#c7ab76]/40"/>
            <button type="button" aria-haspopup="dialog" className={actionClass + ' text-[#963e37]'} onClick={() => { dismiss(); report(); }}>
                <svg aria-hidden="true" className="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinejoin="round" strokeLinecap="round">
                    <path d="M5 21V4c5-4 9 4 15 0v10c-6 4-10-4-15 0"/>
                </svg>
                通報する
            </button>
        </div>}
    </div>;
}

export function ReportDialog({viewer, person, target, close}: {
    viewer:number; person:Member; target?:ReportTarget; close:()=>void;
}) {
    const [message, setMessage] = useState(!!target);
    const [reason, setReason] = useState('');
    const [details, setDetails] = useState('');
    const [error, setError] = useState('');
    const [sending, setSending] = useState(false);
    const [sent, setSent] = useState(false);
    const submitting = useRef(false);
    async function submit(event: FormEvent) {
        event.preventDefault();
        if (submitting.current || sent || !reason || viewer === person.id) return;
        submitting.current = true;
        setSending(true);
        setError('');
        try {
            // 発言IDはサーバーでの権限確認専用。個人チャットを含め、本文は引用しない。
            const subject = message && target ? {source:target.source, message_id:target.message_id} : {source:'profile'};
            const {data} = await axios.post<{ok:boolean}>(`/api/world/users/${person.id}/reports`,
                {...subject, reason, ...(details.trim() && {details:details.trim()})}, {loadingScope:false});
            if (!data?.ok) throw new Error();
            setSent(true);
        } catch (cause) {
            const status = axios.isAxiosError(cause) ? cause.response?.status : undefined;
            setError(status === 429 ? '通報が続いています。時間をおいてお試しください。'
                : status === 403 || status === 404 ? 'この対象は通報できません。通報対象を確認してください。'
                : status === 422 ? '通報対象と入力内容を確認してください。'
                : '通報を送信できませんでした。時間をおいてお試しください。');
        } finally { submitting.current = false; setSending(false); }
    }
    return <SocialDialog title="通報" compact close={() => { if (!submitting.current) close(); }}>
        <p className="mb-3 break-all font-semibold">{person.name} {person.text_id && <small className="font-normal text-stone-600">@{person.text_id}</small>}</p>
        {sent ? <div className="space-y-3">
            <p role="status">通報を受け付けました。運営が内容を確認します。</p>
            <div className="rounded border border-amber-900/20 bg-amber-50/50">
                <MuteAction viewer={viewer} id={person.id}/>
            </div>
            <button type="button" onClick={close} className="world-primary-button">閉じる</button>
        </div> : <form onSubmit={submit} className="space-y-3">
            {target && <fieldset disabled={sending} className="min-w-0 accent-[#73502e]">
                <legend className="font-semibold">通報対象</legend>
                <div className="flex flex-wrap gap-x-5">
                    <label className="flex min-h-9 items-center gap-2">
                        <input type="radio" name="subject" checked={message} onChange={() => setMessage(true)}/>チャットの発言
                    </label>
                    <label className="flex min-h-9 items-center gap-2">
                        <input type="radio" name="subject" checked={!message} onChange={() => setMessage(false)}/>プロフィール
                    </label>
                </div>
            </fieldset>}
            <label className="block">通報理由
                <select required value={reason} disabled={sending} onChange={e => setReason(e.target.value)}
                    className="mt-1 block w-full rounded border border-amber-900/30 bg-white px-2 py-2 text-base">
                    <option disabled value="">理由を選択</option>
                    {Object.entries(reasons).map(([code, label]) => <option key={code} value={code}>{label}</option>)}
                </select>
            </label>
            <label className="block">詳細（任意）
                <textarea rows={3} value={details} maxLength={1000} disabled={sending} onChange={e => setDetails(e.target.value)}
                    className="mt-1 block w-full rounded border border-amber-900/30 bg-white px-2 py-1 text-base"/>
                <span className="block text-right text-xs text-stone-600">{details.length} / 1000</span>
            </label>
            <p className="text-xs text-stone-700">通報内容は運営に送られます。相手には通知されません。</p>
            {error && <p role="alert" className="text-[#963e37]">{error}</p>}
            <div className="flex flex-wrap justify-end gap-2">
                <button type="button" disabled={sending} className="rounded border border-amber-900/30 px-3 py-2" onClick={close}>キャンセル</button>
                <button type="submit" disabled={!reason || sending} className="rounded border border-[#82352c] bg-[#93483d] px-4 py-2 text-white disabled:opacity-50">
                    {sending ? '送信中…' : '通報を送信'}
                </button>
            </div>
        </form>}
    </SocialDialog>;
}
