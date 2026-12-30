import axios from 'axios';
import { useCallback, useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import { ItemThumbnail } from './ItemArtwork';
import LoginBonusBox, { type Reward } from './LoginBonusBox';
import SocialDialog from './social/SocialDialog';

type StampDay = { day: number; received: boolean; items: Reward[]; select_count: number };
type Receipt = StampDay & {
    calendar: StampDay[]; date: string; rewards: Reward[]; tomorrow: Reward[];
    server_now: string; next_reset_at: string; offer_token: string | null;
};
type Selection = { date: string; item_ids: number[]; offer_token: string };

// 未受領の過去日は、今の報酬候補や受領印を出さずに区別する。
function rewardSummary(day: StampDay, today: number) {
    if (day.received) return '受領済み';
    if (day.day < today) return '期限切れ';
    return day.items.length + '種類から' + day.select_count + '種類';
}

function StampBook({receipt}: {receipt: Receipt}) {
    const [start, setStart] = useState(0);
    const [selected, select] = useState<number | null>(null);
    const calendar = useRef<HTMLDivElement>(null);
    const anchor = useRef<HTMLButtonElement>(null);
    const bubble = useRef<HTMLDivElement>(null);
    const bubbleId = useId();
    const days = receipt.calendar.slice(start, start + 50);
    const detail = days.find(row => row.day === selected);

    useEffect(() => {
        // 親のダイアログが開いてから、当日のマスまで必要な分だけスクロールする。
        const frame = requestAnimationFrame(() => {
            calendar.current?.querySelector('[aria-current="date"]')?.scrollIntoView({ block: 'nearest' });
        });
        return () => cancelAnimationFrame(frame);
    }, [start, receipt.day]);

    useLayoutEffect(() => {
        const grid = calendar.current;
        const button = anchor.current;
        const tip = bubble.current;
        if (!grid || !button || !tip) return;
        const position = () => {
            const bounds = grid.getBoundingClientRect();
            const cell = button.getBoundingClientRect();
            const center = cell.left + cell.width / 2 - bounds.left;
            const left = Math.max(0, Math.min(center - tip.offsetWidth / 2, bounds.width - tip.offsetWidth));
            const above = cell.top - bounds.top > bounds.bottom - cell.bottom;
            tip.style.left = left + 'px';
            tip.style.top = (above ? cell.top - bounds.top - tip.offsetHeight - 6 : cell.bottom - bounds.top + 6) + 'px';
            tip.style.setProperty('--arrow-x', (center - left) + 'px');
            tip.dataset.side = above ? 'above' : 'below';
        };
        position();
        const observer = new ResizeObserver(position);
        observer.observe(grid);
        observer.observe(tip);
        return () => observer.disconnect();
    }, [detail]);

    useEffect(() => {
        if (selected === null) return;
        function outside(event: PointerEvent) {
            if (event.target instanceof Node && !calendar.current?.contains(event.target)) select(null);
        }
        document.addEventListener('pointerdown', outside, true);
        return () => document.removeEventListener('pointerdown', outside, true);
    }, [selected]);

    function turnPage(offset: number) {
        select(null);
        setStart(offset);
    }
    return <>
        <div className="mb-2 flex flex-wrap items-center gap-x-2 gap-y-1">
            <h4 className="font-semibold text-amber-950">報酬カレンダー</h4>
            <div className="ml-auto flex shrink-0 items-center gap-2 text-xs">
                <button aria-label="前の50日" disabled={!start} className="p-1 disabled:opacity-30" onClick={()=>turnPage(0)}>‹</button>
                {days[0].day}〜{days[49].day}日目
                <button aria-label="次の50日" disabled={!!start} className="p-1 disabled:opacity-30" onClick={()=>turnPage(50)}>›</button>
            </div>
        </div>
        <div ref={calendar} className="relative" onKeyDown={event => {
            if (event.key === 'Escape' && selected !== null) {
                event.preventDefault();
                event.stopPropagation();
                select(null);
            }
        }} onBlur={event => { if (!event.currentTarget.contains(event.relatedTarget)) select(null); }}>
        <div key={start} onScroll={() => select(null)} className="max-h-[min(42dvh,20rem)] overflow-y-auto overscroll-contain">
            <div className="grid grid-cols-5 gap-1 p-0.5">{days.map(row => {
                const label = row.items.map(i => i.name + ' ×' + i.quantity).join('、');
                const open = selected === row.day;
                const today = row.day === receipt.day;
                const expired = !row.received && row.day < receipt.day;
                return <button key={row.day} type="button" aria-current={today ? 'date' : undefined}
                    aria-label={row.day+'日目 '+rewardSummary(row, receipt.day)+' '+label}
                    ref={open ? anchor : undefined} aria-expanded={open} aria-controls={open ? bubbleId : undefined} onClick={()=>select(open ? null : row.day)}
                    className={'relative flex min-w-0 flex-col items-center gap-0.5 rounded border px-0.5 py-1 aria-expanded:ring-2 aria-expanded:ring-inset aria-expanded:ring-amber-700 aria-[current=date]:border-amber-600 ' +
                        (row.received || expired ? 'border-stone-300 bg-stone-200/70 text-stone-600' : 'border-amber-800/20 bg-amber-50/80 text-amber-950')}>
                    <small className="text-[11px]">{row.day}日目</small>
                    <span className={'flex min-h-5 max-w-full flex-wrap justify-center gap-px '+(row.received ? 'grayscale opacity-55' : '')}>
                        {expired && <small className="text-[10px]">期限切れ</small>}
                        {row.items.map(item=><ItemThumbnail key={item.id} item={item} className={row.items.length > 1 ? 'size-5' : 'size-8 max-w-full'}/>)}
                    </span>
                    {!row.received && row.items.length > 1 && <small className="text-[10px]">{row.select_count}種類選択</small>}
                    {row.received && <span aria-hidden="true" className={'pointer-events-none absolute -rotate-12 rounded-sm border-2 border-double leading-tight font-bold text-red-800 ' +
                        (today ? 'right-0 bottom-0 border-red-800 bg-red-50/90 px-1 text-[14px]' : 'right-0.5 bottom-0.5 border-red-800/65 px-0.5 text-[10px]')}>受領</span>}
                </button>;
            })}</div>
        </div>
        {detail && <div ref={bubble} id={bubbleId} className="group absolute z-10 w-max max-w-full rounded bg-stone-800 px-3 py-2 text-xs text-white shadow-md">
            <span aria-hidden="true" className="absolute left-[var(--arrow-x)] size-2 -translate-x-1/2 rotate-45 bg-stone-800 group-data-[side=below]:-top-1 group-data-[side=above]:-bottom-1"/>
            <strong>{detail.day}日目の報酬　{rewardSummary(detail, receipt.day)}</strong>
            {detail.items.length > 0 ? <ul className="mt-1 grid max-h-[20dvh] gap-0.5 overflow-y-auto">
                {detail.items.map(item => <li key={item.id} className="flex justify-between gap-3">
                    <span>{item.name}</span><span className="shrink-0 tabular-nums">×{item.quantity.toLocaleString('ja-JP')}</span>
                </li>)}
            </ul> : <p>この日の受け取りは終了しました。</p>}
        </div>}
        </div>
    </>;
}

export default function LoginBonus({ owner, open = false, canAnnounce = true, onClose, onReceipt }: {
    owner: number; open?: boolean; canAnnounce?: boolean; onClose?: () => void; onReceipt?: (date: string) => void;
}) {
    const [receipt, setReceipt] = useState<Receipt | null>(null);
    const [error, setError] = useState(false);
    const [notice, setNotice] = useState('');
    const [pending, setPending] = useState<'check' | 'claim' | null>(null);
    const [next, setNext] = useState(0);
    const [showCalendar, setShowCalendar] = useState(false);
    const active = useRef<AbortController | null>(null);
    const seenKey = 'hivee.login-bonus.seen.' + owner;
    const [seen, setSeen] = useState(() => localStorage.getItem(seenKey));

    // 日付照会と受け取りは同時に送らない。確定前の照会結果で倉庫更新後の表示を上書きしない。
    const request = useCallback(async (selection?: Selection) => {
        if (active.current) return;
        const controller = new AbortController();
        active.current = controller;
        setPending(selection ? 'claim' : 'check');
        if (selection) setNotice('');
        try {
            const url = selection ? '/api/world/login-bonus/claim' : '/api/world/login-bonus';
            const { data } = await axios.post<Receipt>(url, selection ?? {}, { signal: controller.signal, loadingScope: false });
            if (controller.signal.aborted) return;
            setReceipt(data);
            setError(false);
            if (data.received) {
                setNotice('');
                onReceipt?.(data.date);
            }
            // 端末の時計やタイムゾーンと無関係に、日本時間の翌0時で再照会する。
            setNext(Date.now() + Math.max(1000, Date.parse(data.next_reset_at) - Date.parse(data.server_now)));
        } catch (cause) {
            if (controller.signal.aborted) return;
            if (selection) {
                const status = axios.isAxiosError(cause) ? cause.response?.status : undefined;
                setNotice(status === 409 ? '日付または報酬が変わりました。今日の候補から選び直してください。'
                    : status === 422 ? '選択を確定できません。候補と選ぶ数を確認してください。'
                    : '受け取りを確認できません。通信状況を確認してもう一度お試しください。');
                // 応答だけ失われて付与済みの場合もあるので、再送前に受取状況を読み直す。
                setNext(0);
            } else {
                setError(true);
                setNext(Date.now() + 60000);
            }
        } finally {
            if (!controller.signal.aborted) {
                active.current = null;
                setPending(null);
            }
        }
    }, [onReceipt]);

    useEffect(() => () => {
        active.current?.abort();
        active.current = null;
    }, []);

    useEffect(() => {
        // インベントリから開き直した場合は、ほかの端末での受取や設定変更も反映する。
        if (open) void request();
    }, [open, request]);

    useEffect(() => {
        const timer = window.setTimeout(() => void request(), Math.max(0, next - Date.now()));
        const resume = () => { if (!document.hidden && (error || Date.now() >= next)) void request(); };
        window.addEventListener('pageshow', resume);
        window.addEventListener('online', resume);
        document.addEventListener('visibilitychange', resume);
        return () => {
            window.clearTimeout(timer);
            window.removeEventListener('pageshow', resume);
            window.removeEventListener('online', resume);
            document.removeEventListener('visibilitychange', resume);
        };
    }, [request, next, error]);

    function close() {
        if (pending === 'claim') return;
        if (receipt) {
            setSeen(receipt.date);
            localStorage.setItem(seenKey, receipt.date);
        }
        setShowCalendar(false);
        onClose?.();
    }
    if (!open && !(canAnnounce && receipt && receipt.date !== seen)) return null;
    return <SocialDialog title="通算ログインボーナス" close={close} compact>
        {error ? <p role="alert">受取状況を確認できませんでした。 <button className="underline" disabled={!!pending} onClick={() => void request()}>再確認</button></p>
            : !receipt ? <p role="status">受取状況を確認しています。</p> : <>
                <h3 className="mb-2 font-bold text-amber-950">通算 {receipt.day} 日目</h3>
                {receipt.received ? <div role="status" className="mb-3 rounded-md border border-amber-800/20 bg-amber-50/80 p-2">
                    <p className="mb-1 text-xs font-semibold text-amber-950">今日の報酬を倉庫に届けました。</p>
                    {receipt.rewards.map(item => <div key={item.id} className="flex items-center gap-2 py-0.5 text-sm">
                        <ItemThumbnail item={item} className="size-8"/>
                        <span className="min-w-0 break-words">{item.name}</span>
                        <span className="ml-auto shrink-0 tabular-nums">×{item.quantity.toLocaleString('ja-JP')}</span>
                    </div>)}
                </div> : <>
                    {notice && <p role="alert" className="mb-2 text-xs text-red-800">{notice}</p>}
                    {/* 日付と候補が同じときだけ、再照会前の選択を引き継ぐ。 */}
                    <LoginBonusBox key={receipt.date + ':' + receipt.offer_token}
                        items={receipt.items} count={receipt.select_count} busy={!!pending || !receipt.offer_token}
                        submitting={pending === 'claim'} onConfirm={ids => {
                            if (receipt.offer_token && ids.length === receipt.select_count) {
                                void request({ date: receipt.date, item_ids: ids, offer_token: receipt.offer_token });
                            }
                        }}/>
                    <p className="mt-2 text-xs text-stone-600">日本時間の0時までにOKで確定してください。閉じた場合はインベントリから開けます。</p>
                    <button type="button" aria-expanded={showCalendar} onClick={() => setShowCalendar(value => !value)}
                        className="my-1 w-full py-2 text-xs text-amber-950 underline underline-offset-4">
                        {showCalendar ? '報酬カレンダーを閉じる' : '報酬カレンダーを見る'}
                    </button>
                </>}
                {(receipt.received || showCalendar) && <StampBook key={receipt.date} receipt={receipt}/>}
                <p className="mt-2 text-xs text-stone-600">{receipt.received && '日本時間の0時に更新。'}ログインしない日があっても通算日数はリセットされません。</p>
            </>}
    </SocialDialog>;
}
