import axios from 'axios';
import { useEffect, useState } from 'react';
import { ItemThumbnail } from './ItemArtwork';
import type { ItemRarity } from './itemRarity';
import SocialDialog from './social/SocialDialog';

type Reward = { id: number; code: string; name: string; category: string; rarity: ItemRarity; quantity: number };
type Receipt = { date: string; day: number; rewards: Reward[]; tomorrow: Reward[]; server_now: string; next_reset_at: string };

function Rewards({ items }: { items: Reward[] }) {
    return <ul className="grid gap-2 sm:grid-cols-2">
        {items.map(item => <li key={item.id} className="flex items-center gap-2 rounded border border-amber-800/20 bg-white/60 p-2">
            <ItemThumbnail item={item} className="size-10"/>
            <span className="grow">{item.name}</span><span className="tabular-nums">×{item.quantity.toLocaleString('ja-JP')}</span>
        </li>)}
    </ul>;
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
    return <SocialDialog title="連続ログインボーナス" close={close}>
        {error ? <p role="alert">受取状況を確認できませんでした。 <button className="underline" onClick={() => setRetry(n => n + 1)}>再確認</button></p>
            : !receipt ? <p role="status">受取状況を確認しています。</p> : <>
                <section className="rounded border border-amber-600/40 bg-amber-50/80 p-3">
                    <h3 className="mb-2 text-lg font-bold text-amber-950">連続 {receipt.day.toLocaleString('ja-JP')} 日目</h3>
                    <p className="mb-2 text-sm">今日の報酬を倉庫に届けました。</p>
                    <Rewards items={receipt.rewards}/>
                </section>
                <h3 className="mb-2 mt-4 font-semibold">明日の報酬 · {(receipt.day + 1).toLocaleString('ja-JP')}日目</h3>
                <Rewards items={receipt.tomorrow}/>
                <p className="mt-3 text-xs text-stone-600">日本時間の0時に更新。ログインが1日空くと1日目に戻ります。</p>
            </>}
    </SocialDialog>;
}
