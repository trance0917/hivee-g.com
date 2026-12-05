import { useEffect, useId, useRef, useState } from 'react';
import axios from 'axios';
import { VILLAGE_STOCK_CHANGED } from '../../villageStockEvents';
import PanelFrame from './PanelFrame';

type Bell = { code: string; name: string; bonus: number; quantity: number };
type Reward = { code: string; name: string; quantity: number; village_bonus: boolean };
type HarvestState = {
    village_id: number | null; village_name: string | null; weight: number; capacity: number;
    at_home: boolean; bells: Bell[]; next_sequence: number; last_rewards: Reward[]; unavailable: string | null;
};

/** 妖精ごとの収穫。押した時点の収穫番号を使い、応答を失った場合も同じ番号で再送する。 */
export default function CharacterHarvestModal({ id, name, onClose }: { id: number; name: string; onClose: () => void }) {
    const dialog = useRef<HTMLDialogElement>(null);
    const sending = useRef(false);
    const loadingScope = useId();
    const url = '/api/characters/' + id + '/harvest';
    const [state, setState] = useState<HarvestState | null>(null);
    const [bell, setBell] = useState<string | null>(null);
    const [result, setResult] = useState<Reward[] | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [revision, setRevision] = useState(0);

    useEffect(() => {
        const element = dialog.current;
        element?.showModal();
        return () => element?.close();
    }, []);

    useEffect(() => {
        const controller = new AbortController();
        axios.get<HarvestState>(url, { signal: controller.signal, loadingScope })
            .then(({ data }) => { if (!controller.signal.aborted) setState(data); })
            .catch(() => { if (!controller.signal.aborted) setError('収穫の状態を取得できませんでした。'); });
        return () => controller.abort();
    }, [url, revision, loadingScope]);

    function refresh() {
        setError(''); setBell(null); setState(null); setResult(null);
        setRevision(value => value + 1);
    }

    async function collect() {
        if (!state?.village_id || state.unavailable || sending.current) return;
        sending.current = true;
        setBusy(true);
        setError('');
        try {
            const { data } = await axios.post<{ rewards: Reward[]; state: HarvestState }>(url, {
                village_id: state.village_id, sequence: state.next_sequence, bell_code: bell,
            }, { loadingScope });
            setState(data.state);
            setResult(data.rewards);
            if (data.rewards.some(item => item.village_bonus)) window.dispatchEvent(new Event(VILLAGE_STOCK_CHANGED));
            setBell(null);
        } catch (cause) {
            const message = axios.isAxiosError(cause) ? cause.response?.data?.message : null;
            setError(message || '結果を受信できませんでした。状態を確認すると直前の収穫が表示されます。');
        } finally {
            sending.current = false;
            setBusy(false);
        }
    }

    return (
        <dialog ref={dialog} aria-label={name + 'の収穫'} onCancel={event => { event.preventDefault(); if (!busy) onClose(); }}
            className="pointer-events-auto fixed inset-0 m-auto max-h-[90dvh] w-[min(96vw,28rem)] overflow-y-auto border-0 bg-transparent p-4 backdrop:bg-stone-900/35">
            <PanelFrame title={name + 'の収穫'} loadingScope={loadingScope} onClose={busy ? undefined : onClose}>
                <div className="space-y-3 px-2 py-3 text-sm text-stone-800">
                    {state && <>
                        <p className="flex flex-wrap justify-between gap-1"><strong>{state.village_name}</strong>
                            <span className="tabular-nums">カバン重量 {state.weight} / {state.capacity}</span></p>
                        {result ? <section aria-live="polite" className="space-y-2">
                            <h3 className="font-bold">カバンに入りました</h3>
                            <HarvestRewards rewards={result} />
                            <button type="button" className="world-primary-button" onClick={() => setResult(null)}>次の収穫を選ぶ</button>
                        </section> : <>
                            <fieldset disabled={busy || !!state.unavailable} className="space-y-1">
                                <legend className="mb-1 font-semibold">使う鈴</legend>
                                <label className="flex items-center gap-2 rounded border border-amber-200 bg-white/60 p-2">
                                    <input type="radio" name={loadingScope} checked={bell === null} onChange={() => setBell(null)} /> 鈴なしで収穫
                                </label>
                                {state.bells.map(item => <label key={item.code}
                                    className={'flex items-center gap-2 rounded border border-amber-200 bg-white/60 p-1.5 ' + (item.quantity ? '' : 'opacity-65')}>
                                    <input type="radio" name={loadingScope} disabled={!item.quantity} checked={bell === item.code}
                                        onChange={() => setBell(item.code)} />
                                    <img width="36" height="36" alt="" src={'/assets/images/items/consumable/' + item.code + '.webp'} />
                                    <span className="flex-1">{item.name}<small className="block">追加で{item.bonus}個</small></span>
                                    <span className="tabular-nums">所持 {item.quantity}</span>
                                </label>)}
                            </fieldset>
                            <p className="text-xs">{state.at_home ? 'カバンの鈴を優先し、所属村では倉庫の鈴も使えます。' : '遠征先では、この妖精がカバンに持っている鈴を使えます。'}</p>
                            {state.unavailable && <p role="status">{state.unavailable}</p>}
                            <button type="button" className="world-primary-button" disabled={busy || !!state.unavailable || !!error} onClick={collect}>
                                {bell ? '鈴を1個使って収穫する' : '収穫する'}
                            </button>
                            {!!state.last_rewards.length && <details className="text-xs"><summary>直前の収穫</summary><HarvestRewards rewards={state.last_rewards} /></details>}
                        </>}
                    </>}
                    {!state && !error && <p role="status">カバンを確認しています…</p>}
                    {error && <div role="alert"><p>{error}</p><button type="button" className="underline" onClick={refresh}>状態を確認</button></div>}
                </div>
            </PanelFrame>
        </dialog>
    );
}

/** 同じ品目に当たった分を個数でまとめ、村の数量限定品の当選も区別する。 */
function HarvestRewards({ rewards }: { rewards: Reward[] }) {
    return <ul>{rewards.map(item => <li key={item.code}>
        {item.name} × {item.quantity}{item.village_bonus && '（村独自アイテム分を含む）'}
    </li>)}</ul>;
}
