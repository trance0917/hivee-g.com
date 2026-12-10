import DismissibleDialog from '@/components/DismissibleDialog';
import { useUser } from '@/stores/useInitialDataStore';
import { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { phase, type Trip } from '../expeditions/types';
import { SpecialtyEmblem } from '../panels/CharacterName';
import PanelFrame from '../panels/PanelFrame';
import { rarities } from '../itemRarity';
import ItemArtwork from '../ItemArtwork';
import { ItemTile } from './InventoryItems';
import './Inventory.css';

type Fairy = {
    id: number; name: string; specialty: 1 | 2; level: number; exp: number;
    village_id: number | null; destination_village_id: number | null;
};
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

type ReturnAction = (fairyId: number) => void;

function ReturnHomeButton({fairy, details, trip, onReturnHome}: {fairy: Fairy; details: Details; trip?: Trip; onReturnHome: ReturnAction}) {
    const home = useUser()?.village_id;
    if (!home || !fairy.village_id || fairy.village_id === home || fairy.destination_village_id ||
        details.moving_to || details.expedition_id || trip) return null;
    return <button type="button" className="rounded border border-amber-800/40 px-2 py-1 text-xs hover:bg-amber-100"
        onClick={() => onReturnHome(fairy.id)}>所属村へ帰還</button>;
}

export function HarvestBagPanel({ fairy, trip, expanded, onClose, onShop, onReturnHome }: { fairy: Fairy; trip?: Trip; expanded: boolean; onClose: () => void; onShop: () => void; onReturnHome: ReturnAction }) {
    const {details, feedback, reload} = useFairyDetails(fairy, trip);
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');
    const reference = useRef('');
    const bag = details?.bag;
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
        } finally {
            setBusy(false); setConfirm(false); reload();
        }
    }
    return <PanelFrame title={fairy.name + 'の収穫バッグ'} onClose={onClose}
        headerAction={bag && <span className={'mr-7 shrink-0 text-[12px] tabular-nums ' + (bag.full ? 'text-amber-800' : 'text-stone-600')}>
            重量 {number.format(bag.weight)} / {number.format(bag.capacity)}
        </span>}>
        <div className={'hivee-inventory harvest-bag ' + (expanded ? 'max-h-[20dvh]' : 'max-h-[min(45dvh,16rem)]')}>
            {feedback || (bag?.items.length ? <ul className="items overscroll-contain">
                {bag.items.map(item => <ItemTile key={bagItemKey(item)} item={item} />)}
            </ul> : <p className="py-4 text-center text-[13px] text-stone-600">バッグは空です。</p>)}
        </div>
        {details && !feedback && <div className="flex flex-wrap items-center justify-end gap-2 px-2 pb-2 text-right text-xs empty:hidden">
            {!confirm && <ReturnHomeButton fairy={fairy} details={details} trip={trip} onReturnHome={onReturnHome}/>}
            {!!bag?.items.length && !!fairy.village_id && !fairy.destination_village_id && !details.expedition_id && !trip && (confirm ? <>
                <p className="w-full">{details.has_eagle ? '1羽派遣し、収穫物をすべて回収しますか？' : 'ショップで籠持ちの大鷲を購入すると、駐屯中の妖精の収穫物をすぐに倉庫へ届けられます。'}</p>
                <button disabled={busy} className="rounded border border-amber-800/40 px-2 py-1" onClick={details?.has_eagle ? collect : onShop}>{details?.has_eagle ? (busy ? '回収中…' : '回収する') : 'ショップへ行く'}</button>
                <button disabled={busy} className="ml-3 underline" onClick={()=>setConfirm(false)}>キャンセル</button>
            </> : <button className={details.has_eagle ? 'rounded border border-amber-800/40 px-2 py-1' : 'text-[12px] underline'} onClick={()=>setConfirm(true)}>{details.has_eagle ? '大鷲で回収する' : 'すぐに回収するには？'}</button>)}
        </div>}
        {message && <p role="status" className="px-2 pb-2 text-xs">{message}</p>}
    </PanelFrame>;
}

function bagItemKey(item: BagItem) {
    return item.instance_id === null ? 'item-' + item.item_id : 'gear-' + item.instance_id;
}

function FairyDetails({ fairy, trip, onReturnHome }: { fairy: Fairy; trip?: Trip; onReturnHome: ReturnAction }) {
    const {details, feedback} = useFairyDetails(fairy, trip);
    if (feedback || !details) return feedback;
    const {bag} = details;
    const status = trip ? phase[trip.state] : details.moving_to ? details.moving_to + 'へ移動中' : details.expedition_id ? '遠征中' : '駐屯中';
    return <>
        <div className="mb-4 flex flex-wrap items-baseline gap-x-4 gap-y-1 border-b border-amber-900/15 pb-3 text-sm">
            <strong>Lv {details.level}</strong><span>経験値 {details.exp_progress_percent.toFixed(2)}%</span>
            <span>駐屯地　{details.garrison ?? '未設定'}</span><span className="text-[#5d7158]">{status}</span>
        </div>
        <section aria-label="妖精のバッグ">
            <div className="flex flex-wrap items-baseline justify-between gap-1">
                <h3 className="font-semibold">バッグ</h3>
                <span className="text-sm tabular-nums">重量　<strong>{number.format(bag.weight)}</strong> / {number.format(bag.capacity)}</span>
            </div>
            <progress aria-label="バッグの重量" className={'my-2 block h-2 w-full ' + (bag.full ? 'accent-amber-700' : 'accent-[#758b5d]')}
                max={Math.max(1, bag.capacity)} value={Math.min(bag.weight, bag.capacity)} />
            {bag.full && <p className="mb-2 text-xs text-amber-900">{bag.weight > bag.capacity ? '重量超過' : '重量上限に到達'}・荷下ろしすると再び収穫に出発できます。</p>}
            <BagItems items={bag.items} />
            <div className="mt-2 text-right"><ReturnHomeButton fairy={fairy} details={details} trip={trip} onReturnHome={onReturnHome}/></div>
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

export default function FairyDetailsModal({ fairies, trips, onClose, onReturnHome }: { fairies: Fairy[]; trips: Trip[]; onClose: () => void; onReturnHome: ReturnAction }) {
    const dialog = useRef<HTMLDialogElement>(null);
    const [selectedId, select] = useState(fairies[0]?.id);
    const index = Math.max(0, fairies.findIndex(fairy => fairy.id === selectedId));
    const fairy = fairies[index];
    const multiple = fairies.length > 1;
    useEffect(() => {
        const element = dialog.current;
        element?.showModal();
        return () => element?.close();
    }, []);
    function step(direction: number) {
        select(fairies[(index + direction + fairies.length) % fairies.length].id);
    }
    const trip = trips.find(t => t.state !== 'done' && t.members.some(m => m.mine && !m.settled_at && m.id === fairy?.id));
    return <DismissibleDialog ref={dialog} aria-label="妖精の詳細" onCancel={e => { e.preventDefault(); onClose(); }}
        className="pointer-events-auto fixed inset-0 m-auto max-h-[95dvh] w-[min(96vw,35rem)] border-0 bg-transparent p-3 backdrop:bg-white/40 backdrop:backdrop-blur-sm">
        <PanelFrame scrollBody title="妖精の詳細" onClose={onClose}>
            {fairy && <div className="px-2 pb-3 sm:px-4">
                <div className="mb-3 flex items-center gap-2">
                    {multiple && <button type="button" className={arrowClass} aria-label="前の妖精" onClick={() => step(-1)}>‹</button>}
                    <SpecialtyEmblem specialty={fairy.specialty} />
                    {multiple ? <>
                        <select aria-label="表示する妖精" value={fairy.id} onChange={e => select(Number(e.target.value))}
                            className="min-w-0 flex-1 truncate rounded border border-amber-900/25 bg-[#fffaf0] p-1.5 font-semibold">
                            {fairies.map(f => <option key={f.id} value={f.id}>{f.name}</option>)}
                        </select>
                        <span className="whitespace-nowrap text-xs tabular-nums text-stone-600">{index + 1} / {fairies.length}</span>
                        <button type="button" className={arrowClass} aria-label="次の妖精" onClick={() => step(1)}>›</button>
                    </> : <h3 className="break-all text-lg font-semibold">{fairy.name}</h3>}
                </div>
                <FairyDetails key={fairy.id} fairy={fairy} trip={trip} onReturnHome={onReturnHome} />
            </div>}
        </PanelFrame>
    </DismissibleDialog>;
}
