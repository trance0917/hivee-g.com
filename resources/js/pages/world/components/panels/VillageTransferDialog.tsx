import DismissibleDialog from '@/components/DismissibleDialog';
import { useEffect, useId, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import axios from 'axios';
import { useInitialDataStore } from '@/stores/useInitialDataStore';
import PanelFrame from './PanelFrame';
import { orderReference } from '../shop/shopTypes';

type TransferPreview = { origin_id: number; previous_transfer: string | null; cooldown_hours: number };

export default function VillageTransferDialog({ hex, name, onClose }: { hex: string; name: string; onClose: () => void }) {
    const dialog = useRef<HTMLDialogElement>(null);
    const sending = useRef(false);
    const [reference] = useState(orderReference);
    const [preview, setPreview] = useState<TransferPreview | null>(null);
    const [message, setMessage] = useState('');
    const [busy, setBusy] = useState(false);
    const loadingScope = useId();
    const url = '/api/villages/' + encodeURIComponent(hex) + '/transfer';

    useEffect(() => {
        const element = dialog.current;
        element?.showModal();
        const controller = new AbortController();
        axios.get<TransferPreview>(url, { loadingScope, signal: controller.signal })
            .then(({ data }) => { if (!controller.signal.aborted) setPreview(data); })
            .catch(error => {
                if (!controller.signal.aborted) setMessage(error.response?.data?.message || '移籍条件を取得できませんでした。');
            });
        return () => { controller.abort(); element?.close(); };
    }, [url, loadingScope]);

    async function confirm() {
        if (sending.current || !preview) return;
        sending.current = true;
        setBusy(true);
        setMessage('');
        try {
            const { data } = await axios.post(url, { ...preview, reference }, { loadingScope });
            useInitialDataStore.getState().setInitialData(data);
            onClose();
        } catch (cause) {
            if (axios.isAxiosError(cause) && [404, 409, 422].includes(cause.response?.status ?? 0)) setPreview(null);
            setMessage((axios.isAxiosError(cause) && cause.response?.data?.message) || '移籍の結果を確認できませんでした。もう一度お試しください。');
        } finally {
            sending.current = false;
            setBusy(false);
        }
    }

    const hours = preview?.cooldown_hours ?? 0;
    const period = hours % 24 === 0 ? hours / 24 + '日間' : hours + '時間';
    return createPortal(<DismissibleDialog ref={dialog} aria-label="所属村の移籍"
        onCancel={event => { event.preventDefault(); if (!sending.current) onClose(); }}
        className="pointer-events-auto fixed inset-0 m-auto max-h-[94dvh] w-[min(96vw,27rem)] border-0 bg-transparent p-3 backdrop:bg-white/35 backdrop:backdrop-blur-sm">
        <PanelFrame scrollBody title="所属村の移籍" onClose={busy ? undefined : onClose} loadingScope={loadingScope}>
            <div className="space-y-3 px-3 py-3">
                {preview && <>
                    <p>「{name}」に移籍しますか？</p>
                    {hours > 0 && <p className="text-sm font-semibold text-red-800">移籍後{period}は、他の村へ移籍できません。</p>}
                </>}
                {message && <p role="alert" className="text-sm text-red-800">{message}</p>}
                {!message && !preview && <p role="status">移籍条件を確認中…</p>}
                <div className="flex flex-wrap justify-end gap-2">
                    <button type="button" disabled={busy} onClick={onClose} className="rounded border border-amber-800/35 px-3 py-1.5">
                        {preview ? 'キャンセル' : '閉じる'}
                    </button>
                    {preview && <button type="button" disabled={busy} onClick={confirm} className="world-primary-button">移籍する</button>}
                </div>
            </div>
        </PanelFrame>
    </DismissibleDialog>, document.body);
}
