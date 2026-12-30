import { useEffect, useEffectEvent, useRef, useState } from 'react';
import axios from 'axios';
import { ItemImage } from '../panels/VillageHarvestItems';
import { rarities } from '../itemRarity';
import { duration, isMyActiveTrip, nextPhaseLabel, phase, type Reward, type Trip } from './types';
import JournalIcon from './JournalIcon';

type Tab = 'active' | 'results';
type Props = {
    trips: Trip[]; now: number; unreadCount: number; hasOlder: boolean; initialTab?: Tab; initialResult?: number;
    markRead: (id: number, characterIds: number[]) => Promise<void>; onTrip: (id: number) => void;
    onBag: (fairyId: number) => void;
};
const arrivalDate = new Intl.DateTimeFormat('ja-JP', {month:'numeric', day:'numeric', hour:'2-digit', minute:'2-digit', timeZone:'Asia/Tokyo'});

function lastReturn(trip: Trip) {
    return trip.members.filter(m => m.mine && m.settled_at).map(m => m.settled_at!).sort().at(-1) ?? trip.return_at;
}

function RewardImage({reward}: {reward: Reward}) {
    return <ItemImage item={{...reward, category_code:reward.category, source:reward.village_bonus ? 'village' : 'terrain', specialty:null}}/>;
}

function Rewards({trip, onBag}: {trip: Trip; onBag: Props['onBag']}) {
    const mine = trip.members.filter(m => m.mine && m.rewards !== undefined);
    return <div className="journal-rewards" id={'journal-result-'+trip.id}>
        {mine.map(m => <section key={m.id} className="mb-2 last:mb-0">
            <h4 className="font-semibold">{m.name}</h4>
            {m.unloaded_at_return === true && <small>倉庫にお届け済み</small>}
            {m.unloaded_at_return === false && <small>帰着時はバッグに保管　<button type="button"
                className="underline" onClick={() => onBag(m.id)} aria-label={m.name+'のバッグを開く'}>バッグを開く</button></small>}
            <ul>{(m.rewards ?? []).flatMap((r, i) =>
                // 宝箱はまとめて1枠で発見を知らせる。
                Array.from({length:r.treasure ? 1 : r.quantity}, (_, unit) => <li key={i+'-'+unit} className={'relative ' + rarities[r.rarity].frame}>
                    {r.first_harvest && unit === 0 && <span aria-label="初めて収穫したアイテム"
                        className="absolute -top-1 -right-1 rounded-full bg-red-700 px-1.5 font-sans text-[10px] leading-4 font-bold text-white shadow-sm">new</span>}
                    <span className="block size-9"><RewardImage reward={r}/></span>
                    {r.treasure && <small className="font-bold text-amber-800">宝箱「{r.treasure}」発見！</small>}
                    {r.name}{r.treasure && ' ×'+r.quantity}<small>{rarities[r.rarity].label}</small>
                    {r.mastery_bonus && <small>{r.mastery_bonus === 'tree' ? '精霊樹熟練ボーナス' : '熟練ボーナス'}</small>}
                </li>))}</ul>
            <small>獲得EXP　＋{m.exp?.toLocaleString('ja-JP')}</small>
        </section>)}
    </div>;
}

export default function ExpeditionJournal({trips, now, unreadCount, hasOlder, initialTab, initialResult, markRead, onTrip, onBag}: Props) {
    const [chosenTab, setTab] = useState<Tab | undefined>(initialTab);
    const tab = chosenTab ?? (unreadCount ? 'results' : 'active');
    const [expanded, setExpanded] = useState(initialResult);
    const [older, setOlder] = useState<Trip[]>([]);
    const [more, setMore] = useState<boolean>();
    const [listError, setListError] = useState('');
    const [readError, setReadError] = useState<number>();
    const [loading, setLoading] = useState(false);
    const pageRequest = useRef<AbortController | null>(null);
    const inFlight = useRef(new Set<string>());
    const initialOpened = useRef(false);
    const [linked, setLinked] = useState<Trip>();
    const [linkError, setLinkError] = useState(false);
    const [attempt, setAttempt] = useState(0);
    const active = trips.filter(isMyActiveTrip);
    const recent = trips.filter(t => t.members.some(m => m.mine && m.rewards !== undefined));
    const reports = [...new Map([...older, ...recent].map(t => [t.id, t])).values()]
        .sort((a,b) => Date.parse(lastReturn(b)!) - Date.parse(lastReturn(a)!) || b.id-a.id);

    const found = reports.some(t => t.id === initialResult);
    const displayed = linked && !found ? [linked, ...reports] : reports;
    useEffect(() => {
        if (!initialResult || found) return;
        const controller = new AbortController();
        setLinkError(false);
        axios.get<Trip>('/api/expeditions/'+initialResult+'/result', {signal:controller.signal, loadingScope:false})
            .then(({data}) => { if (!controller.signal.aborted) setLinked(data); })
            .catch(() => { if (!controller.signal.aborted) setLinkError(true); });
        return () => controller.abort();
    }, [initialResult, found, attempt]);

    async function acknowledge(t: Trip) {
        const ids = t.members.filter(m => m.mine && m.rewards !== undefined).map(m => m.id);
        const key = [t.id, ...ids].join(':');
        if (!t.unread || !ids.length || inFlight.current.has(key)) return;
        inFlight.current.add(key);
        setReadError(undefined);
        try {
            await markRead(t.id, ids);
            setLinked(row => row?.id === t.id ? {...row, unread:false} : row);
            setOlder(rows => rows.map(row => row.id === t.id ? {...row, unread:false} : row));
        } catch {
            setReadError(t.id);
        } finally {
            inFlight.current.delete(key);
        }
    }
    // 開いた明細に後続の妖精の結果が加わった場合も、実際に表示した分を既読にする。
    const openReport = tab === 'results' ? displayed.find(t => t.id === expanded && t.unread) : undefined;
    const visibleResults = openReport && [openReport.id, ...openReport.members
        .filter(m => m.mine && m.rewards !== undefined).map(m => m.id)].join(':');
    const readOpenReport = useEffectEvent(() => {
        if (openReport && !document.hidden) void acknowledge(openReport);
    });
    useEffect(() => {
        if (!visibleResults) return;
        const readVisible = () => readOpenReport();
        readVisible();
        document.addEventListener('visibilitychange', readVisible);
        return () => document.removeEventListener('visibilitychange', readVisible);
    }, [visibleResults]);
    useEffect(() => {
        const report = initialResult && (trips.find(t => t.id === initialResult && t.members.some(m => m.mine && m.rewards !== undefined)) ?? linked);
        if (report && !initialOpened.current) {
            initialOpened.current = true;
            document.getElementById('journal-result-'+report.id)?.scrollIntoView({block:'nearest'});
        }
    }, [initialResult, trips, linked]);
    useEffect(() => () => pageRequest.current?.abort(), []);

    async function loadOlder() {
        if (pageRequest.current || !reports.length) return;
        const controller = new AbortController();
        pageRequest.current = controller;
        setLoading(true); setListError('');
        try {
            const {data} = await axios.get<{trips:Trip[]; has_more:boolean}>('/api/expeditions/results', {
                params:{before:reports[reports.length-1].id}, signal:controller.signal, loadingScope:false,
            });
            // 取得中の新着で20件の境界が動いても、すでに開いた履歴を保持する。
            setOlder([...reports, ...data.trips]); setMore(data.has_more);
        } catch {
            if (!controller.signal.aborted) setListError('以前の収穫結果を取得できませんでした。');
        } finally {
            pageRequest.current = null;
            if (!controller.signal.aborted) setLoading(false);
        }
    }
    return <div className="exp-journal">
        <div className="journal-tabs" role="group" aria-label="手帳の表示">
            <button className="relative" aria-pressed={tab==='active'} onClick={()=>setTab('active')}>
                遠征状況
                {active.length > 0 && <>
                    <span aria-hidden="true" className="absolute top-0.5 right-0.5 size-2 rounded-full bg-[#91afc5]"/>
                    <span className="sr-only">、進行中{active.length}件</span>
                </>}
            </button>
            <button aria-pressed={tab==='results'} onClick={()=>setTab('results')}>収穫結果{unreadCount>0 && ' · '+unreadCount.toLocaleString('ja-JP')+'件未読'}</button>
        </div>
        <div className="journal-list">
            {tab==='active' ? <>
                {active.map(t => {
                    const next = t.state === 'returning'
                        ? t.members.filter(m => m.mine && !m.settled_at && m.returns_at).map(m => m.returns_at!).sort()[0] ?? t.next_at
                        : t.next_at;
                    return <button type="button" className="journal-entry journal-row w-full" key={t.id} onClick={()=>onTrip(t.id)}>
                    <JournalIcon/><span className="grow"><small>{phase[t.state]} ・ {t.members.length}体</small>
                    <strong>{t.title || t.destination+'で収穫'}</strong><small>{t.members.map(m=>m.name).join('・')}</small></span>
                    {next && <small className="journal-countdown shrink-0 text-right" data-phase={t.state}>
                        {t.state === 'outbound' && t.members.length === 3 ? '収穫開始まで' : nextPhaseLabel[t.state]}
                        <span>{duration(Math.max(0, Math.ceil((Date.parse(next) - now)/1000)))}</span>
                    </small>}
                    <span aria-hidden="true">›</span>
                </button>; })}
                {!active.length && <p>進行中の遠征はありません。</p>}
            </> : <>
                {initialResult && !found && !linked && (linkError
                    ? <p role="alert">指定の収穫結果を取得できませんでした。 <button className="underline" onClick={()=>setAttempt(n=>n+1)}>再試行</button></p>
                    : <p role="status">収穫結果を読み込み中…</p>)}
                {displayed.map(t => {
                    const mine = t.members.filter(m => m.mine && m.rewards !== undefined);
                    const first = mine.find(m => m.rewards?.length)?.rewards?.[0];
                    const returned = lastReturn(t);
                    const isOpen = expanded === t.id;
                    return <article className="journal-entry" data-read={!t.unread} key={t.id}>
                        <button type="button" className="journal-row w-full" aria-expanded={isOpen}
                            onClick={()=>{setTab('results'); setExpanded(isOpen ? undefined : t.id);}}>
                            <span className="journal-art">{first ? <RewardImage reward={first}/> : <JournalIcon/>}</span>
                            <span className="grow min-w-0"><small><span className="journal-state">{t.unread ? '未読' : '既読'}</span>
                                {t.mode==='solo' ? '単独収穫' : '合同収穫'}</small>
                                <strong>{t.title || t.destination+'で収穫'}</strong>
                                <small>{returned && arrivalDate.format(new Date(returned))} 帰着 ・ {mine.map(m=>m.name).join('・')}</small>
                            </span><span className="journal-arrow" aria-hidden="true">›</span>
                        </button>
                        {isOpen && <Rewards trip={t} onBag={onBag}/>}
                        {readError===t.id && <p role="alert">既読を保存できませんでした。 <button className="underline" onClick={()=>acknowledge(t)}>再試行</button></p>}
                    </article>;
                })}
                {!displayed.length && !initialResult && <p>帰着した遠征はありません。</p>}
                {listError && <p role="alert">{listError}</p>}
                {(more ?? hasOlder) && <button className="exp-choice" disabled={loading} onClick={loadOlder}>{loading ? '読み込み中…' : '以前の結果をもっと見る'}</button>}
            </>}
        </div>
    </div>;
}
