import { useEffect, useId, useRef, useState } from 'react';
import axios from 'axios';
import { useUser } from '@/stores/useInitialDataStore';
import { WeaponDetails, type WeaponInfo } from '../WeaponDetails';
import { orderReference } from '../shop/shopTypes';
import PanelFrame from './PanelFrame';

type Stock = { id: number; instance_id: number; code: string; name: string; quantity: number; weapon: WeaponInfo };
type Recipe = { id: number; code: string; name: string; output_quantity: number;
    ingredients: { item_id: number; name: string; quantity: number; owned: number }[] };
type Armory = { at_home: boolean; equipped_id: number | null; equipped_instance_id: number | null; specialty: 1 | 2;
    weapons: Stock[]; recipes: Recipe[]; carried: number };
const smallButton = 'rounded border border-amber-600/60 bg-amber-50 px-3 py-1 text-sm hover:bg-white disabled:opacity-50';

export default function CharacterWeaponModal({ id, name, onClose }: { id: number; name: string; onClose: () => void }) {
    const dialog = useRef<HTMLDialogElement>(null);
    const sending = useRef(false);
    const userId = useUser()?.id;
    const loadingScope = useId();
    const url = '/api/characters/' + id;
    const [data, setData] = useState<Armory | null>(null);
    const [revision, setRevision] = useState(0);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [tab, setTab] = useState<'weapons' | 'craft'>('weapons');

    useEffect(() => {
        const element = dialog.current;
        element?.showModal();
        return () => element?.close();
    }, []);
    useEffect(() => {
        const controller = new AbortController();
        axios.get<Armory>(url + '/weapons', { signal: controller.signal, loadingScope })
            .then(({ data }) => { if (!controller.signal.aborted) setData(data); })
            .catch(() => { if (!controller.signal.aborted) setError('武器の情報を読み込めませんでした。'); });
        return () => controller.abort();
    }, [url, revision, loadingScope]);

    async function perform(action: () => Promise<unknown>, message: string) {
        if (sending.current || !data) return;
        sending.current = true;
        setBusy(true);
        setNotice('');
        setError('');
        try {
            await action();
            setNotice(message);
        } catch (cause) {
            setError((axios.isAxiosError(cause) && cause.response?.data?.message) || '通信を確認して、もう一度お試しください。');
        } finally {
            // 他のタブや移動・荷下ろしで在庫が変わり得る。失敗時もサーバーの状態に戻す。
            setData(null);
            setRevision(n => n + 1);
            sending.current = false;
            setBusy(false);
        }
    }
    function equip(item: Stock) {
        const takingOff = data?.equipped_instance_id === item.instance_id;
        void perform(() => axios.put(url + '/weapons', {
            previous_instance_id: data?.equipped_instance_id, instance_id: takingOff ? null : item.instance_id,
            previous_item_id: data?.equipped_id, item_id: takingOff ? null : item.id,
        }, { loadingScope }), takingOff ? item.name + 'を倉庫に戻しました。' : item.name + 'を装備しました。');
    }
    function craftKey(recipe: Recipe) {
        return 'hivee:craft:' + userId + ':' + recipe.id;
    }
    function craft(recipe: Recipe) {
        void perform(async () => {
            // 通信切断や再読込後も、同じ材料を二重に消費しないよう依頼番号を再利用する。
            const key = craftKey(recipe);
            const reference = sessionStorage.getItem(key) || orderReference();
            sessionStorage.setItem(key, reference);
            try {
                await axios.post('/api/workshop/crafts', { recipe_id: recipe.id, reference }, { loadingScope });
            } catch (cause) {
                const status = axios.isAxiosError(cause) ? cause.response?.status : undefined;
                if (status && [404, 409, 422].includes(status)) sessionStorage.removeItem(key);
                throw cause;
            }
            sessionStorage.removeItem(key);
        }, recipe.name + 'を製作し、倉庫に入れました。');
    }

    return <dialog ref={dialog} aria-label={name + 'の武器'} onCancel={e => { e.preventDefault(); if (!busy) onClose(); }}
        className="pointer-events-auto fixed inset-0 m-auto max-h-[92dvh] w-[min(96vw,34rem)] overflow-y-auto border-0 bg-transparent p-4 backdrop:bg-white/45 backdrop:backdrop-blur-sm">
        <PanelFrame title={name + 'の武器'} onClose={busy ? undefined : onClose} loadingScope={loadingScope}>
            <div className="space-y-3 px-2 py-3 text-sm text-stone-800" aria-busy={busy}>
                <div className="flex gap-2">
                    {(['weapons', 'craft'] as const).map(value => <button key={value} className={smallButton + ' aria-pressed:bg-amber-200'}
                        aria-pressed={tab === value} onClick={() => setTab(value)}>{value === 'craft' ? '倉庫で製作' : '装備と荷物'}</button>)}
                </div>
                {error && <p role="alert">{error} <button className="underline" disabled={busy}
                    onClick={() => { setError(''); setData(null); setRevision(n => n + 1); }}>再読み込み</button></p>}
                {notice && <p role="status">{notice}</p>}
                {data && (tab === 'weapons' ? <>
                    {!data.at_home && <p>装備の付け替えと荷下ろしは、所属村に帰還すると利用できます。</p>}
                    {data.weapons.length === 0 && <p>倉庫に武器がありません。</p>}
                    {data.weapons.map(item => <section key={item.instance_id} className="rounded border border-amber-200 bg-white/65 p-2">
                        <div className="mb-1 flex items-center gap-2">
                            <img className="size-10 object-contain" src={'/assets/images/items/equipment/' + item.code + '.webp'} alt="" />
                            <strong className="grow">{item.name} {data.equipped_instance_id === item.instance_id && <small>装備中</small>}</strong>
                            <button className={smallButton} disabled={busy || !data.at_home} onClick={() => equip(item)}>
                                {data.equipped_instance_id === item.instance_id ? '外す' : '装備する'}</button>
                        </div>
                        <WeaponDetails weapon={item.weapon} specialty={data.specialty} />
                    </section>)}
                    <div className="flex items-center justify-between border-t border-amber-200 pt-2">
                        <span>カバンの荷物 {data.carried.toLocaleString()}個</span>
                        <button className={smallButton} disabled={busy || !data.at_home || !data.carried}
                            onClick={() => void perform(() => axios.post(url + '/unload', {}, { loadingScope }), '荷物をすべて倉庫に移しました。')}>すべて荷下ろし</button>
                    </div>
                </> : data.recipes.map(recipe => <section key={recipe.id} className="rounded border border-amber-200 bg-white/65 p-2">
                    <div className="flex items-center gap-2">
                        <img className="size-10 object-contain" src={'/assets/images/items/equipment/' + recipe.code + '.webp'} alt="" />
                        <strong className="grow">{recipe.name} ×{recipe.output_quantity}</strong>
                        <button className={smallButton} disabled={busy || (!sessionStorage.getItem(craftKey(recipe)) &&
                            (!recipe.ingredients.length || recipe.ingredients.some(i => i.owned < i.quantity)))}
                            onClick={() => craft(recipe)}>{sessionStorage.getItem(craftKey(recipe)) ? '前回の製作を再確認' : '製作する'}</button>
                    </div>
                    <ul className="mt-1 text-xs">{recipe.ingredients.map(i => <li key={i.item_id}>{i.name}　必要 {i.quantity} / 所持 {i.owned}</li>)}</ul>
                </section>))}
            </div>
        </PanelFrame>
    </dialog>;
}
