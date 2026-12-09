import DismissibleDialog from '@/components/DismissibleDialog';
import {useEffect, useId, useRef, useState} from 'react';
import axios from 'axios';
import {useInitialDataStore} from '@/stores/useInitialDataStore';
import {useWorldUIStore} from '../../stores/useWorldUIStore';
import PanelFrame from './PanelFrame';

type Edit = {previousName: string | null; version: number; close: () => void};

export default function VillageNamingDialog({hex, edit}: {hex: string; edit?: Edit}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const sending = useRef(false);
    const loadingScope = useId();
    const [name, setName] = useState(edit?.previousName ?? '');
    const rename = edit?.previousName != null;
    const title = rename ? '村名の変更' : '村の命名';
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const setInitialData = useInitialDataStore(state => state.setInitialData);

    useEffect(() => {
        const element = dialog.current;
        element?.showModal();
        return () => element?.close();
    }, []);

    async function finish(decision: 'name' | 'skip') {
        if (sending.current) return;
        sending.current = true;
        setBusy(true);
        setError('');
        try {
            const owner = useInitialDataStore.getState().user?.id;
            const payload = decision === 'name'
                ? {decision: rename ? 'rename' : 'name', name: name.trim(), version: edit?.version}
                : {decision};
            const result = await axios.put('/api/villages/' + encodeURIComponent(hex) + '/name', payload, {
                loadingScope, validateStatus: status => status === 200 || status === 409,
            });
            if (useInitialDataStore.getState().user?.id !== owner) return;
            if (result.status === 409) {
                // 入村案内が最新状態への同期で閉じても、先に確定した名前は確認できる。
                useWorldUIStore.getState().setVillageNameNotice({owner, message: result.data.message});
                setInitialData(result.data.initial_data);
            } else {
                setInitialData(result.data);
            }
            edit?.close();
        } catch (cause) {
            setError((axios.isAxiosError(cause) && cause.response?.data?.errors?.name?.[0])
                || (axios.isAxiosError(cause) && cause.response?.data?.message)
                || '村の名前を確定できませんでした。もう一度お試しください。');
        } finally {
            sending.current = false;
            setBusy(false);
        }
    }

    return <DismissibleDialog ref={dialog} aria-label={title} onCancel={event => {event.preventDefault(); if (!sending.current) edit?.close();}}
        className="m-auto max-h-[96dvh] w-[min(96vw,27rem)] border-0 bg-transparent p-4 backdrop:bg-white/25 backdrop:backdrop-blur-sm">
        <PanelFrame scrollBody isCenterDecoration title={title} loadingScope={loadingScope}>
            <form className="space-y-4 px-5 py-4" onSubmit={event => {event.preventDefault(); void finish('name');}}>
                {edit ? <p>{rename ? '「' + edit.previousName + '」の新しい村名を入力してください。' : '村の名前を決めてください。'}確定すると村人に通知されます。</p>
                    : <p>あなたが初めての村人です。<br/>村の名前を決めてください。</p>}
                <label className="block">村の名前
                    <input required value={name} onChange={event => setName(event.target.value)} placeholder="32文字以内"
                        className="mt-1 block w-full rounded border border-amber-800/40 bg-white px-3 py-2"/>
                </label>
                {error && <p role="alert" className="text-sm text-red-800">{error}</p>}
                <div className="flex flex-wrap items-center justify-end gap-2">
                    {edit ? <button type="button" disabled={busy} onClick={edit.close} className="underline">キャンセル</button>
                        : <button type="button" disabled={busy} onClick={() => void finish('skip')} className="text-[14px] underline">今は決めない</button>}
                    <button disabled={busy || !name.trim() || name.trim() === edit?.previousName} className="world-primary-button">
                        {rename ? 'この名前に変更する' : 'この名前に決める'}
                    </button>
                </div>
            </form>
        </PanelFrame>
    </DismissibleDialog>;
}
