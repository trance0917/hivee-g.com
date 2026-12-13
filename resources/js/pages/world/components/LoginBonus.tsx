import axios from 'axios';
import { useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import { ItemThumbnail } from './ItemArtwork';
import type { ItemRarity } from './itemRarity';
import SocialDialog from './social/SocialDialog';

type Reward = { id: number; code: string; name: string; category: string; rarity: ItemRarity; quantity: number };
type StampDay = {day: number; received: boolean; items: Reward[]};
type Receipt = { calendar: StampDay[]; date: string; day: number; rewards: Reward[]; tomorrow: Reward[]; server_now: string; next_reset_at: string };

function StampBook({receipt}: {receipt: Receipt}) {
    const [start, setStart] = useState(0);
    const [selected, select] = useState<number | null>(null);
    const calendar = useRef<HTMLDivElement>(null);
    const anchor = useRef<HTMLButtonElement>(null);
    const bubble = useRef<HTMLDivElement>(null);
    const bubbleId = useId();
    const days = receipt.calendar.slice(start, start + 50);
    const detail = days.find(row => row.day === selected);
    const receivedItems = receipt.rewards.map(item =>
        item.quantity > 1 ? `${item.name} ×${item.quantity.toLocaleString('ja-JP')}` : item.name
    ).join('、');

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
            <div className="flex min-w-0 flex-[1_1_15rem] flex-wrap items-baseline gap-x-2 gap-y-0.5">
                <h3 className="font-bold text-amber-950">連続 {receipt.day} 日目</h3>
                {receivedItems && <p className="min-w-0 flex-[1_1_9rem] text-xs text-stone-700">
                    {receivedItems}を手に入れました。
                </p>}
            </div>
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
                const receivedToday = row.received && row.day === receipt.day;
                return <button key={row.day} type="button" aria-current={receivedToday ? 'date' : undefined} aria-label={row.day+'日目 '+label+(row.received ? ' 受領済み' : '')}
                    ref={open ? anchor : undefined} aria-expanded={open} aria-controls={open ? bubbleId : undefined} onClick={()=>select(open ? null : row.day)}
                    className={'relative flex min-w-0 flex-col items-center gap-0.5 rounded border px-0.5 py-1 aria-expanded:ring-2 aria-expanded:ring-inset aria-expanded:ring-amber-700 ' +
                        (row.received ? 'border-stone-300 bg-stone-200/70 text-stone-600' : 'border-amber-800/20 bg-amber-50/80 text-amber-950')}>
                    <small className="text-[11px]">{row.day}日目</small>
                    <span className={'flex min-h-5 max-w-full flex-wrap justify-center gap-px '+(row.received ? 'grayscale opacity-55' : '')}>
                        {row.items.map(item=><ItemThumbnail key={item.id} item={item} className={row.items.length > 1 ? 'size-5' : 'size-8 max-w-full'}/>)}
                    </span>
                    {row.received && <span aria-hidden="true" className={'pointer-events-none absolute -rotate-12 rounded-sm border-2 border-double leading-tight font-bold text-red-800 ' +
                        (receivedToday ? 'right-0 bottom-0 border-red-800 bg-red-50/90 px-1 text-[14px]' : 'right-0.5 bottom-0.5 border-red-800/65 px-0.5 text-[10px]')}>受領</span>}
                </button>;
            })}</div>
        </div>
        {detail && <div ref={bubble} id={bubbleId} className="group absolute z-10 w-max max-w-full rounded bg-stone-800 px-3 py-2 text-xs text-white shadow-md">
            <span aria-hidden="true" className="absolute left-[var(--arrow-x)] size-2 -translate-x-1/2 rotate-45 bg-stone-800 group-data-[side=below]:-top-1 group-data-[side=above]:-bottom-1"/>
            <strong>{detail.day}日目の報酬</strong>
            {detail.items.length > 0 ? <ul className="mt-1 grid max-h-[20dvh] gap-0.5 overflow-y-auto">
                {detail.items.map(item => <li key={item.id} className="flex justify-between gap-3">
                    <span>{item.name}</span><span className="shrink-0 tabular-nums">×{item.quantity.toLocaleString('ja-JP')}</span>
                </li>)}
            </ul> : <p>報酬はありません。</p>}
        </div>}
        </div>
    </>;
}

export default function LoginBonus({ owner, open = false, canAnnounce = true, onClose, onReceipt }: {
    owner: number; open?: boolean; canAnnounce?: boolean; onClose?: () => void; onReceipt?: (date: string) => void;
}) {
    const [receipt, setReceipt] = useState<Receipt | null>(null);
    const [error, setError] = useState(false);
    const [retry, setRetry] = useState(0);
    const seenKey = 'hivee.login-bonus.seen.' + owner;
    const [seen, setSeen] = useState(() => localStorage.getItem(seenKey));
    useEffect(() => {
        const controller = new AbortController();
        let timer: number;
        let next = 0;
        let pending = false;
        async function check() {
            if (pending || Date.now() < next || controller.signal.aborted) return;
            pending = true;
            let delay = 60000;
            try {
                const { data } = await axios.post<Receipt>('/api/world/login-bonus', {}, { signal: controller.signal, loadingScope: false });
                if (controller.signal.aborted) return;
                setReceipt(data);
                onReceipt?.(data.date);
                setError(false);
                delay = Math.max(1000, Date.parse(data.next_reset_at) - Date.parse(data.server_now));
                next = Date.now() + delay;
            } catch {
                if (!controller.signal.aborted) setError(true);
            } finally {
                pending = false;
                if (!controller.signal.aborted) {
                    window.clearTimeout(timer);
                    timer = window.setTimeout(() => { next = 0; void check(); }, delay);
                }
            }
        }
        const resume = () => { if (!document.hidden) void check(); };
        void check();
        window.addEventListener('pageshow', resume);
        window.addEventListener('online', resume);
        document.addEventListener('visibilitychange', resume);
        return () => {
            controller.abort();
            window.clearTimeout(timer);
            window.removeEventListener('pageshow', resume);
            window.removeEventListener('online', resume);
            document.removeEventListener('visibilitychange', resume);
        };
    }, [owner, onReceipt, retry]);

    function close() {
        if (receipt) {
            setSeen(receipt.date);
            localStorage.setItem(seenKey, receipt.date);
        }
        onClose?.();
    }
    if (!open && !(canAnnounce && receipt && receipt.date !== seen)) return null;
    return <SocialDialog title="連続ログインボーナス" close={close} compact>
        {error ? <p role="alert">受取状況を確認できませんでした。 <button className="underline" onClick={() => setRetry(n => n + 1)}>再確認</button></p>
            : !receipt ? <p role="status">受取状況を確認しています。</p> : <>
                <StampBook key={receipt.date} receipt={receipt}/>
                <p className="mt-3 text-xs text-stone-600">日本時間の0時に更新。ログインが1日空くと1日目に戻ります。</p>
            </>}
    </SocialDialog>;
}
