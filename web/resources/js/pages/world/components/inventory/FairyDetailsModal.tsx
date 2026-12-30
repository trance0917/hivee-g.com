import DismissibleDialog from '@/components/DismissibleDialog';
import { useUser } from '@/stores/useInitialDataStore';
import { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import {bossStatus, useBossBoard} from '../bosses/state';
import { activeTripFor, type Trip } from '../expeditions/types';
import { SpecialtyEmblem } from '../panels/CharacterName';
import { ExperienceBar } from '../panels/ExperienceGauge';
import PanelFrame from '../panels/PanelFrame';
import PanelGuide from '../guides/PanelGuide';
import { rarities } from '../itemRarity';
import ItemArtwork from '../ItemArtwork';
import { ItemTile } from './InventoryItems';
import FairyList, { statusFor, type Fairy } from './FairyList';
import FairyAvatar from '../FairyAvatar';
import './Inventory.css';

type BagItem = {
    item_id: number; instance_id: number | null; code: string; name: string; category: string;
    rarity: keyof typeof rarities; quantity: number; unit_weight: number;
};
type Details = {
    has_eagle: boolean;
    level: number; exp_progress_percent: number; garrison: string | null; moving_to: string | null;
    expedition_id: number | null; bag: { weight: number; capacity: number; full: boolean; items: BagItem[] };
};
const number = new Intl.NumberFormat('ja-JP');
const arrowClass = 'size-9 shrink-0 rounded border border-[#d8bd8c] bg-[#fffaf0] text-xl text-[#74542d] hover:bg-[#f2e6cd]';

function useFairyDetails(fairy: Fairy, trip?: Trip) {
    const [details, setDetails] = useState<Details | null>(null);
    const [failed, setFailed] = useState(false);
    const [revision, setRevision] = useState(0);
    useEffect(() => {
        // 詳細と収穫バッグを同時に開いていても、荷物と大鷲の残数を両方に反映する。
        const refresh = () => setRevision(n => n + 1);
        window.addEventListener('hivee:eagle-collected', refresh);
        return () => window.removeEventListener('hivee:eagle-collected', refresh);
    }, []);
    useEffect(() => {
        const request = new AbortController();
        setFailed(false);
        axios.get<Details>('/api/characters/' + fairy.id + '/details', { signal: request.signal, loadingScope: false })
            .then(({data}) => { if (!request.signal.aborted) setDetails(data); })
            .catch(() => { if (!request.signal.aborted) setFailed(true); });
        return () => request.abort();
    }, [fairy.id, fairy.exp, fairy.village_id, fairy.destination_village_id, trip?.id, trip?.state, revision]);

    const feedback = failed ? <p role="alert" className="py-4 text-sm">妖精の情報を読み込めませんでした。 <button className="underline" onClick={() => setRevision(n => n + 1)}>再読み込み</button></p>
        : !details && <p role="status" className="py-4 text-sm text-stone-600">バッグを確認しています…</p>;
    return {details, feedback, reload: () => setRevision(n => n + 1)};
}

type BagProps = { fairy: Fairy; trip?: Trip; onShop: () => void; onReturnHome: (fairyId: number) => void };
const actionClass = 'rounded border border-amber-800/40 px-2 py-1 text-xs hover:bg-amber-100';

function BagActions({fairy, details, trip, onReturnHome, onShop, reload, className}: BagProps & {
    details: Details; reload: () => void; className: string;
}) {
    const home = useUser()?.village_id;
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');
    const reference = useRef('');
    // 討伐中は駐屯地に帰着するまで大鷲を呼べない。
    const deployed=useBossBoard(s=>s.active.some(row=>row.character_id===fairy.id));
    if (deployed || !fairy.village_id || fairy.destination_village_id || fairy.arrives_at || details.moving_to || details.expedition_id || trip) return null;
    const hasItems = details.bag.items.length > 0;
    const canReturn = !!home && fairy.village_id !== home;
    async function collect() {
        if (busy) return;
        setBusy(true);
        try {
            reference.current ||= crypto.randomUUID?.() ?? 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => {
                const n = crypto.getRandomValues(new Uint8Array(1))[0] & 15;
                return (c === 'x' ? n : (n & 3) | 8).toString(16);
            });
            await axios.post('/api/characters/' + fairy.id + '/eagle-collection', {reference: reference.current}, {loadingScope:false});
            reference.current = '';
            setMessage('大鷲が収穫物を倉庫に届けました。');
            window.dispatchEvent(new Event('hivee:eagle-collected'));
        } catch (e) {
            setMessage(axios.isAxiosError(e) && e.response?.data?.message || '回収できませんでした。');
            reload();
        } finally {
            setBusy(false); setConfirm(false);
        }
    }
    return <div className={'flex flex-wrap items-center justify-end gap-2 text-right text-xs empty:hidden ' + className}>
        {confirm && hasItems ? <>
            <p className="w-full">{details.has_eagle ? '1羽派遣し、収穫物をすべて回収しますか？' : 'ショップで籠持ちの大鷲を購入すると、駐屯中の妖精の収穫物をすぐに倉庫へ届けられます。'}</p>
            <button type="button" disabled={busy} className={actionClass} onClick={details.has_eagle ? collect : onShop}>
                {details.has_eagle ? (busy ? '回収中…' : '回収する') : 'ショップへ行く'}
            </button>
            <button type="button" disabled={busy} className="underline" onClick={() => setConfirm(false)}>キャンセル</button>
        </> : <>
            {canReturn && <button type="button" className={actionClass} onClick={() => onReturnHome(fairy.id)}>所属村へ帰還</button>}
            {hasItems && <button type="button" className={details.has_eagle ? actionClass : 'text-[12px] underline'}
                onClick={() => { setMessage(''); setConfirm(true); }}>
                {details.has_eagle ? '大鷲で回収する' : 'すぐに回収するには？'}
            </button>}
        </>}
        {message && <p role="status" className="w-full">{message}</p>}
    </div>;
}

export function HarvestBagPanel({ fairy, trip, expanded, onClose, onShop, onReturnHome }: BagProps & { expanded: boolean; onClose: () => void }) {
    const {details, feedback, reload} = useFairyDetails(fairy, trip);
    const bag = details?.bag;
    return <PanelFrame title={fairy.name + 'の収穫バッグ'} onClose={onClose}
        // 満杯でも帰還できることを、バッグから直接確認できるようにする。
        help={<PanelGuide topic="storage" related={['results', 'travel']}/>}
        headerAction={bag && <span className={'shrink-0 text-[12px] tabular-nums ' + (bag.full ? 'text-amber-800' : 'text-stone-600')}>
            重量 {number.format(bag.weight)} / {number.format(bag.capacity)}
        </span>}>
        <div className={'hivee-inventory harvest-bag ' + (expanded ? 'max-h-[20dvh]' : 'max-h-[min(45dvh,16rem)]')}>
            {feedback || (bag?.items.length ? <ul className="items overscroll-contain">
                {bag.items.map(item => <ItemTile key={bagItemKey(item)} item={item} />)}
            </ul> : <p className="py-4 text-center text-[13px] text-stone-600">バッグは空です。</p>)}
        </div>
        {details && !feedback && <BagActions fairy={fairy} trip={trip} details={details} reload={reload}
            onReturnHome={onReturnHome} onShop={onShop} className="px-2 pb-2" />}
    </PanelFrame>;
}

function bagItemKey(item: BagItem) {
    return item.instance_id === null ? 'item-' + item.item_id : 'gear-' + item.instance_id;
}

function FairyDetails({ fairy, trip, onReturnHome, onShop }: BagProps) {
    // バッグを開いたまま到着したときも右下の銘板と同じ状態を表示する。
    const raid=useBossBoard(s=>s.active.find(row=>row.character_id===fairy.id));
    const {details, feedback, reload} = useFairyDetails(fairy, trip);
    if (feedback || !details) return feedback;
    const {bag} = details;
    // 駐屯地名と現在の行動を分けて、移動中も両方を確認できるようにする。
    const activity = trip && statusFor(fairy, trip);
    const status = raid ? raid.name + '・' + bossStatus(raid).label : activity?.label ?? (details.moving_to ? details.moving_to + 'へ移動中' : details.expedition_id ? '遠征中' : '駐屯中');
    const statusColor = raid?.phase === 'bossReturning' ? 'bg-amber-50 text-amber-800'
        : activity?.returning || raid?.phase === 'bossWaiting' ? 'bg-red-50 text-red-800'
        : raid || trip || details.moving_to || details.expedition_id ? 'bg-sky-50 text-sky-800' : 'bg-[#e8f0df] text-[#416039]';
    return <>
        <ExperienceBar kind="character" name={fairy.name} level={details.level} percent={details.exp_progress_percent} />
        <dl className="mt-2 mb-3 flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-amber-900/15 pb-2">
            <div className="flex min-w-0 items-baseline gap-2">
                <dt className="shrink-0 text-xs text-stone-600">駐屯地</dt>
                <dd className="break-all text-sm font-semibold">{details.garrison ?? '未設定'}</dd>
            </div>
            <div className="ml-auto min-w-0">
                <dt className="sr-only">状態</dt>
                <dd className={'flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-semibold ' + statusColor}>
                    <span aria-hidden="true" className="size-1.5 shrink-0 rounded-full bg-current" />
                    <span className="break-all">{status}</span>
                </dd>
            </div>
        </dl>
        <section aria-label="妖精のバッグ">
            <div className="flex flex-wrap items-baseline justify-between gap-1">
                <h3 className="font-semibold">バッグ</h3>
                <span className="text-sm tabular-nums">重量　<strong>{number.format(bag.weight)}</strong> / {number.format(bag.capacity)}</span>
            </div>
            <progress aria-label="バッグの重量" className={'my-2 block h-2 w-full ' + (bag.full ? 'accent-amber-700' : 'accent-[#758b5d]')}
                max={Math.max(1, bag.capacity)} value={Math.min(bag.weight, bag.capacity)} />
            {bag.full && <p className="mb-2 text-xs text-amber-900">{bag.weight > bag.capacity ? '重量超過' : '重量上限に到達'}・荷下ろしすると再び収穫に出発できます。</p>}
            <BagItems items={bag.items} />
            <BagActions fairy={fairy} trip={trip} details={details} reload={reload}
                onReturnHome={onReturnHome} onShop={onShop} className="mt-2" />
        </section>
    </>;
}

function BagItems({ items }: { items: BagItem[] }) {
    if (!items.length) return <p className="py-4 text-center text-sm text-stone-600">バッグは空です。</p>;
    return <ul className="grid max-h-[45dvh] gap-1.5 overflow-y-auto sm:grid-cols-2">
                {items.map(item => {
                    const grade = rarities[item.rarity];
                    return <li key={bagItemKey(item)}
                        className="flex min-w-0 items-center gap-2 rounded border border-amber-900/15 bg-[#fffcf5] p-1.5">
                        <span className={'grid size-10 shrink-0 place-items-center rounded border p-0.5 [&_img]:size-full [&_img]:object-contain ' + grade.frame}>
                            <ItemArtwork item={item} />
                        </span>
                        <div className="min-w-0 flex-1"><strong className="block break-all text-sm">{item.name}</strong>
                            <span className="text-xs text-stone-600">{grade.label}・重量 {number.format(item.unit_weight)} / 個</span></div>
                        <span className="shrink-0 pr-1 text-sm tabular-nums">{number.format(item.quantity)}個</span>
                    </li>;
                })}
    </ul>;
}

export default function FairyDetailsModal({ fairies, trips, clockOffset, onClose, onReturnHome, onShop }: {
    fairies: Fairy[]; trips: Trip[]; clockOffset: number; onClose: () => void;
    onReturnHome: BagProps['onReturnHome']; onShop: () => void;
}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const [selectedId, select] = useState<number | null>(null);
    const multiple = fairies.length > 1;
    const index = multiple ? fairies.findIndex(fairy => fairy.id === selectedId) : 0;
    const fairy = fairies[index];
    const title = fairy ? '妖精の詳細' : '妖精一覧';
    useEffect(() => {
        const element = dialog.current;
        element?.showModal();
        return () => element?.close();
    }, []);
    function step(direction: number) {
        select(fairies[(index + direction + fairies.length) % fairies.length].id);
    }
    return <DismissibleDialog ref={dialog} aria-label={title} onCancel={e => { e.preventDefault(); onClose(); }}
        className={`pointer-events-auto fixed inset-0 m-auto max-h-[95dvh] border-0 bg-transparent p-3 backdrop:bg-white/40 backdrop:backdrop-blur-sm ${fairy ? 'w-[min(96vw,35rem)]' : 'w-[min(96vw,46rem)]'}`}>
        <PanelFrame scrollBody title={title} onClose={onClose}
            help={<PanelGuide topic="travel" related={['village', 'storage']}/>}
            headerAction={multiple && fairy && <button type="button" className="text-xs underline" onClick={() => select(null)}>‹ 一覧に戻る</button>}>
            {!fairy ? <FairyList fairies={fairies} trips={trips} clockOffset={clockOffset} onSelect={select}/> : <div className="px-2 pb-3 sm:px-4">
                <div className="mb-3 flex items-center gap-2">
                    {multiple && <button type="button" className={arrowClass} aria-label="前の妖精" onClick={() => step(-1)}>‹</button>}
                    {/* 小さな画面では紋章を顔の端に添えて、妖精の切り替え欄の幅を保つ。 */}
                    <span className="relative shrink-0">
                        <span aria-hidden="true"><FairyAvatar fairy={fairy} className="size-11 border border-[#c5a16a]"/></span>
                        <span className="absolute -right-1 -bottom-1 rounded-full bg-[#fffaf0] p-0.5">
                            <SpecialtyEmblem specialty={fairy.specialty} level={fairy.level} size="size-5"/>
                        </span>
                    </span>
                    {multiple ? <>
                        <select aria-label="表示する妖精" value={fairy.id} onChange={e => select(Number(e.target.value))}
                            className="min-w-0 flex-1 truncate rounded border border-amber-900/25 bg-[#fffaf0] p-1.5 font-semibold">
                            {fairies.map(f => <option key={f.id} value={f.id}>{f.name}</option>)}
                        </select>
                        <span className="whitespace-nowrap text-xs tabular-nums text-stone-600">{index + 1} / {fairies.length}</span>
                        <button type="button" className={arrowClass} aria-label="次の妖精" onClick={() => step(1)}>›</button>
                    </> : <h3 className="break-all text-lg font-semibold">{fairy.name}</h3>}
                </div>
                <FairyDetails key={fairy.id} fairy={fairy} trip={activeTripFor(trips, fairy.id)} onReturnHome={onReturnHome} onShop={onShop} />
            </div>}
        </PanelFrame>
    </DismissibleDialog>;
}
