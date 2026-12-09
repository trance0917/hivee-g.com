import DismissibleDialog from '@/components/DismissibleDialog';
import { useLayoutEffect, useRef } from 'react';
import PanelFrame from '../panels/PanelFrame';
import type { InventoryItem } from './InventoryItems';

export default function ItemUseConfirmation({ item, onCancel, onConfirm }: {
    item: InventoryItem; onCancel: () => void; onConfirm: () => void;
}) {
    const dialog = useRef<HTMLDialogElement>(null);
    useLayoutEffect(() => {
        const element = dialog.current;
        element?.showModal();
        return () => element?.close();
    }, []);
    const effect = item.use_effect;
    return <DismissibleDialog ref={dialog} aria-label="アイテム使用の確認" aria-describedby="inventory-use-question"
        onCancel={event => { event.preventDefault(); event.stopPropagation(); onCancel(); }}
        onKeyDown={event => {
            if (event.key === 'Escape') {
                // 二重のモーダルなので、このキー操作は確認画面の取り消しだけで完結させる。
                event.preventDefault();
                event.stopPropagation();
                onCancel();
            }
        }}
        className="pointer-events-auto fixed inset-0 m-auto max-h-[92dvh] w-[min(94vw,26rem)] border-0 bg-transparent p-3 backdrop:bg-white/45 backdrop:backdrop-blur-sm">
        <PanelFrame scrollBody title="アイテム使用の確認">
            <div className="space-y-3 px-2 py-3 text-stone-800">
                <p id="inventory-use-question">「{item.name}」を1個使用しますか？</p>
                {effect?.code === 'village_transfer_reset' ? <p className="text-sm">移籍の待機期間を解除し、すぐに次の村を選べます。</p> : effect && <p className="text-sm">倉庫の上限が{effect.amount.toLocaleString()}個増えます。
                    （{effect.seconds == null ? '永久' : effect.seconds.toLocaleString() + '秒間'}）</p>}
                <div className="flex flex-wrap justify-end gap-2">
                    <button type="button" onClick={onCancel} className="rounded border border-amber-800/35 bg-white/70 px-4 py-2">キャンセル</button>
                    <button type="button" onClick={onConfirm} className="rounded border border-amber-900/50 bg-[#775225] px-4 py-2 text-white hover:bg-[#65441d]">使用する</button>
                </div>
            </div>
        </PanelFrame>
    </DismissibleDialog>;
}
