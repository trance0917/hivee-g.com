import { useEffect, useState } from 'react';
import axios from 'axios';
import { bossAssetUrl } from '../../bossAssets';
import { useWorldMapController } from '../../context/WorldMapContext';
import { travelDuration } from '../panels/travelDuration';
import SocialDialog from '../social/SocialDialog';
import { activeBossesAt, bossCenter } from './bossProgress';
import { message, path, type ActiveBoss } from './state';

type Response = { now: number; events: ActiveBoss[] };
const pageSize = 20;

export default function ActiveBosses({ close }: { close: () => void }) {
    const { ready, focusVillage } = useWorldMapController();
    const [events, setEvents] = useState<ActiveBoss[]>();
    const [now, setNow] = useState(0);
    const [error, setError] = useState('');
    const [revision, retry] = useState(0);
    const [limit, setLimit] = useState(pageSize);

    // 一覧を開いている間だけ全国分を取得する。復帰時は再同期し、古い通信は採用しない。
    useEffect(() => {
        let pending: AbortController | undefined;
        let offset = 0;
        const tick = () => {
            if (!document.hidden) setNow(Math.floor((Date.now() + offset) / 1000));
        };
        async function load() {
            pending?.abort();
            if (document.hidden) return;
            const request = pending = new AbortController();
            try {
                const { data } = await axios.get<Response>(path + '/active', {
                    signal: request.signal, loadingScope: false, timeout: 12000,
                });
                if (request.signal.aborted) return;
                offset = data.now * 1000 - Date.now();
                tick();
                setEvents(data.events);
                setError('');
            } catch (cause) {
                if (!request.signal.aborted) setError(message(cause));
            }
        }
        void load();
        const timer = window.setInterval(tick, 1000);
        const poll = window.setInterval(load, 15000);
        document.addEventListener('visibilitychange', load);
        return () => {
            pending?.abort();
            clearInterval(timer);
            clearInterval(poll);
            document.removeEventListener('visibilitychange', load);
        };
    }, [revision]);

    // 一覧からは地図だけ移動する。詳細・派遣には移動先で取得したピンの署名が必要。
    function visit(boss: ActiveBoss) {
        close();
        focusVillage(bossCenter(boss));
    }
    const active = activeBossesAt(events ?? [], now);
    return <SocialDialog title="開催中のボス" close={close}>
        {error ? <p role="alert" className="text-red-800">{error} <button type="button" className="underline"
            onClick={() => { setError(''); setEvents(undefined); retry(n => n + 1); }}>再読み込み</button></p>
            : !events ? <p role="status">全国のボスを探しています…</p>
            : !active.length ? <p role="status">今はどの地域にもボスが出現していません。</p>
            : <>
                <p className="font-semibold text-emerald-950">全国で{active.length}体が出現中</p>
                <p className="mb-3 text-xs leading-relaxed text-stone-700">
                    地図に移動し、ボスをタップすると討伐に参加できます。参加人数には現地へ向かっている人も含みます。
                </p>
                {!ready && <p role="status">地図を準備しています…</p>}
                <ul className="space-y-2">
                    {active.slice(0, limit).map(boss => <li key={boss.id}>
                        <button type="button" sound-effect="click-1" disabled={!ready} onClick={() => visit(boss)}
                            className="grid w-full grid-cols-[3.5rem_minmax(0,1fr)] items-center gap-x-3 gap-y-2 rounded-md border border-[#d6b78c] bg-[#fffaf0] p-2 text-left hover:bg-amber-50 disabled:opacity-60 sm:grid-cols-[5rem_minmax(0,1fr)_auto_auto] sm:gap-x-4">
                            <img width="80" height="64" loading="lazy" alt="" src={bossAssetUrl(boss.code, 'webp')}
                                className="h-14 w-full rounded object-cover object-right sm:h-16" />
                            <span className="[overflow-wrap:anywhere]">
                                <strong className="block text-base text-emerald-950">{boss.name}</strong>
                                <span className="text-xs text-stone-700">{boss.place}</span>
                            </span>
                            <span className="col-span-2 flex flex-wrap items-center justify-between gap-x-3 tabular-nums sm:col-span-1 sm:flex-col sm:items-end">
                                <span>参加 {boss.participants.toLocaleString()}人</span>
                                <strong className="text-red-900">残り {travelDuration(boss.ends_at - now)}</strong>
                            </span>
                            <span className="col-span-2 rounded bg-[#214d43] px-3 py-2 text-center text-xs font-semibold text-amber-50 sm:col-span-1">地図へ</span>
                        </button>
                    </li>)}
                </ul>
                {limit < active.length && <button type="button" className="mt-2 min-h-11 w-full underline"
                    onClick={() => setLimit(n => n + pageSize)}>さらに表示</button>}
            </>}
    </SocialDialog>;
}
