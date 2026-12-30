import DismissibleDialog from '@/components/DismissibleDialog';
import { useEffect, useId, useRef, useState } from 'react';
import axios from 'axios';
import PanelFrame from '../panels/PanelFrame';
import PanelGuide from '../guides/PanelGuide';
import { orderReference } from '../shop/shopTypes';
import { categories, ItemDetails, ItemTile, type InventoryItem } from './InventoryItems';
import ItemUseConfirmation from './ItemUseConfirmation';
import ItemDiscardConfirmation from './ItemDiscardConfirmation';
import { isOverCapacity, type WarehouseUsage } from './useWarehouseWarning';
import './Inventory.css';

type Inventory = WarehouseUsage & { items: InventoryItem[] };

export default function InventoryModal({ userId, onClose, stockRevision, onLoginBonus, onUsage }: {
    userId: number; onClose: () => void; stockRevision: object; onLoginBonus: () => void;
    onUsage: (usage: WarehouseUsage) => void;
}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const sending = useRef(false);
    const reading = useRef<AbortController | null>(null);
    const loadingScope = useId();
    const [stock, setStock] = useState<Inventory | null>(null);
    const [revision, setRevision] = useState(0);
    const [category, setCategory] = useState<keyof typeof categories>('all');
    const [selected, setSelected] = useState('');
    const [itemToUse, setItemToUse] = useState<InventoryItem | null>(null);
    const [itemToDiscard, setItemToDiscard] = useState<InventoryItem | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    useEffect(() => {
        const element = dialog.current;
        element?.showModal();
        return () => element?.close();
    }, []);
    useEffect(() => {
        // 開いたまま帰着した場合も、ゲージとトップパネルに同じ倉庫の実数を反映する。
        if (sending.current) return;
        const controller = new AbortController();
        reading.current = controller;
        axios.get<Inventory>('/api/inventory', { signal: controller.signal, loadingScope })
            .then(({ data }) => { if (!controller.signal.aborted) setStock(data); })
            .catch(() => { if (!controller.signal.aborted) setError('持ち物を読み込めませんでした。'); });
        return () => controller.abort();
    }, [loadingScope, revision, stockRevision]);
    useEffect(() => {
        if (stock) onUsage(stock);
    }, [stock, onUsage]);

    async function submitAction(path: string, key: string, payload: Record<string, unknown>, message: (data: Inventory) => string) {
        if (sending.current) return;
        sending.current = true;
        // 使用・廃棄前の読み込みが後から届いても、操作後の残数を戻さない。
        reading.current?.abort();
        setItemToUse(null);
        setItemToDiscard(null);
        setBusy(true);
        setNotice('');
        setError('');
        try {
            // 応答だけが失われた場合は、同じ操作を再確認しても同じ受付番号で照会する。
            const reference = sessionStorage.getItem(key) || orderReference();
            sessionStorage.setItem(key, reference);
            const { data } = await axios.post<Inventory>(path, { ...payload, reference }, { loadingScope });
            sessionStorage.removeItem(key);
            setStock(data);
            setNotice(message(data));
        } catch (cause) {
            if (axios.isAxiosError(cause) && [409, 422].includes(cause.response?.status ?? 0)) {
                sessionStorage.removeItem(key);
                setRevision(n => n + 1);
            }
            setError((axios.isAxiosError(cause) && cause.response?.data?.message) || '通信を確認してもう一度お試しください。');
        } finally {
            sending.current = false;
            setBusy(false);
        }
    }
    function confirmUse() {
        const item = itemToUse;
        if (!item?.use_effect) return;
        return submitAction('/api/inventory/uses', 'hivee:inventory-use:' + userId + ':' + item.item_id,
            { item_id: item.item_id, expected_effect: item.use_effect }, data => item.use_effect?.code === 'village_transfer_reset'
                ? '移籍の待機期間を解除しました。'
                : item.name + 'を1個使いました。倉庫の上限は' + data.capacity.toLocaleString() + '個です。');
    }
    function confirmDiscard(quantity: string) {
        const item = itemToDiscard;
        if (!item) return;
        return submitAction('/api/inventory/discards', ['hivee:inventory-discard', userId, item.key, quantity].join(':'),
            { item_id: item.item_id, instance_id: item.id, quantity },
            () => item.name + 'を' + BigInt(quantity).toLocaleString('ja-JP') + '個捨てました。');
    }
    const visible = stock?.items.filter(item => category === 'all' || item.category === category) ?? [];
    const active = visible.find(item => item.key === selected) ?? visible[0];
    const overCapacity = stock !== null && isOverCapacity(stock);
    return <><DismissibleDialog ref={dialog} aria-label="インベントリ" onCancel={e => { e.preventDefault(); if (!sending.current) onClose(); }}
        className="pointer-events-auto fixed inset-0 m-auto max-h-[94dvh] w-[min(98vw,58rem)] border-0 bg-transparent p-3 backdrop:bg-white/45 backdrop:backdrop-blur-sm">
        {/* 倉庫に見当たらない品の届け先も案内する。 */}
        <PanelFrame scrollBody title="インベントリ" onClose={busy ? undefined : onClose} loadingScope={loadingScope}
            help={<PanelGuide topic="storage" related={['results', 'offering', 'supplies']}/>}>
            <div className="hivee-inventory" aria-busy={busy}>
                {error && <p role="alert" className="py-2">{error} <button className="underline" disabled={busy} onClick={() => {
                    setError(''); setRevision(n => n + 1);
                }}>再読み込み</button></p>}
                {stock && <>
                    <div className="capacity"><span>倉庫　{stock.used.toLocaleString()} / {stock.capacity.toLocaleString()} 個</span>
                        <progress aria-label="倉庫使用数" data-over-capacity={overCapacity}
                            aria-valuetext={`${stock.used} / ${stock.capacity} 個${overCapacity ? '、上限超過' : ''}`}
                            max={stock.capacity} value={Math.min(stock.used, stock.capacity)} />
                        <button type="button" onClick={onLoginBonus} disabled={busy} className="ml-auto text-sm underline">ログインボーナス</button>
                    </div>
                    <div className="filters" role="group" aria-label="品目の分類">
                        {(Object.keys(categories) as (keyof typeof categories)[]).map(code =>
                            <button key={code} aria-pressed={category === code} onClick={() => setCategory(code)}>{categories[code]}</button>)}
                    </div>
                    <div className="layout"><div className="items" role="group" aria-label="所持アイテム">
                        {visible.map(item => <ItemTile key={item.key} item={item} selected={active?.key === item.key} onSelect={() => setSelected(item.key)} />)}
                    </div>
                    {active && <ItemDetails item={active} busy={busy} onUse={() => setItemToUse(active)} onDiscard={() => setItemToDiscard(active)} />}</div>
                    {!visible.length && <p className="py-2 text-sm">{stock.items.length ? 'この分類のアイテムはありません。' : '倉庫は空です。'}</p>}
                </>}
                {notice && <p role="status" className="mt-2 text-sm text-green-900">{notice}</p>}
            </div>
        </PanelFrame>
    </DismissibleDialog>
        {itemToUse && <ItemUseConfirmation item={itemToUse} onCancel={() => setItemToUse(null)} onConfirm={confirmUse} />}
        {itemToDiscard && <ItemDiscardConfirmation item={itemToDiscard} onCancel={() => setItemToDiscard(null)} onConfirm={confirmDiscard} />}
    </>;
}
