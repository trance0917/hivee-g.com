import DismissibleDialog from '@/components/DismissibleDialog';
import { useId, useLayoutEffect, useRef, useState } from 'react';
import PanelFrame from '../panels/PanelFrame';
import type { InventoryItem } from './InventoryItems';

export default function ItemDiscardConfirmation({ item, onCancel, onConfirm }: {
    item: InventoryItem; onCancel: () => void; onConfirm: (quantity: string) => void;
}) {
    const max = BigInt(item.discardable_quantity);
    const [confirming, setConfirming] = useState(max === 1n);
    const [input, setInput] = useState('1');
    const count = /^\d{1,20}$/.test(input) ? BigInt(input) : 0n;
    const dialog = useRef<HTMLDialogElement>(null);
    const cancel = useRef<HTMLButtonElement>(null);
    const title = confirming ? '廃棄の確認' : '捨てる個数';
    const fieldId = useId();

    useLayoutEffect(() => {
        const element = dialog.current;
        element?.showModal();
        return () => element?.close();
    }, []);
    useLayoutEffect(() => {
        if (confirming) cancel.current?.focus();
    }, [confirming]);

    return <DismissibleDialog ref={dialog} aria-label={title}
        onCancel={event => { event.preventDefault(); event.stopPropagation(); onCancel(); }}
        className="pointer-events-auto fixed inset-0 m-auto max-h-[92dvh] w-[min(94vw,26rem)] border-0 bg-transparent p-3 backdrop:bg-white/45 backdrop:backdrop-blur-sm">
        <PanelFrame scrollBody title={title}>
            <div className="space-y-4 px-2 py-3 text-stone-800">
                {confirming ? <>
                    <p>「{item.name}」を<strong>{count.toLocaleString('ja-JP')}個</strong>捨てますか？</p>
                    <p className="text-sm text-red-900">捨てたアイテムは元に戻せません。</p>
                </> : <>
                    <p>{item.name}</p>
                    <label htmlFor={fieldId} className="block text-sm">捨てる個数（最大 {max.toLocaleString('ja-JP')} 個）</label>
                    <div className="flex items-center gap-2">
                        <button type="button" aria-label="1個減らす" disabled={count <= 1n}
                            className="rounded border px-3 py-1 disabled:opacity-40" onClick={() => setInput(String(count - 1n))}>−</button>
                        <input id={fieldId} type="text" inputMode="numeric" maxLength={20} value={input}
                            onChange={event => setInput(event.target.value)} className="w-24 rounded border bg-white px-2 py-1 text-center"/>
                        <button type="button" aria-label="1個増やす" disabled={count >= max}
                            className="rounded border px-3 py-1 disabled:opacity-40" onClick={() => setInput(String(count + 1n))}>＋</button>
                    </div>
                </>}
                <div className="flex flex-wrap justify-end gap-2">
                    <button type="button" ref={cancel} onClick={onCancel} className="rounded border border-amber-800/35 px-4 py-2">キャンセル</button>
                    {confirming
                        ? <button type="button" onClick={() => onConfirm(String(count))} className="rounded bg-red-900 px-4 py-2 text-white">捨てる</button>
                        : <button type="button" disabled={count < 1n || count > max} onClick={() => setConfirming(true)}
                            className="rounded bg-[#775225] px-4 py-2 text-white disabled:opacity-40">確認へ</button>}
                </div>
            </div>
        </PanelFrame>
    </DismissibleDialog>;
}
