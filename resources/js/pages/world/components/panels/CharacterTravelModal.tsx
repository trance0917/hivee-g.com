import { useEffect, useId, useRef, useState } from 'react';
import axios from 'axios';
import { useInitialDataStore, useUser } from '@/stores/useInitialDataStore';
import PanelFrame from './PanelFrame';
import CharacterName from './CharacterName';
import { travelDuration } from './travelDuration';

type Candidate = { id: number; name: string; level: number; specialty: 1 | 2; origin_id: number; steps: number | null; seconds: number | null; unavailable: string | null };
type Options = { village_name: string; characters: Candidate[] };

export default function CharacterTravelModal({ hex, onClose }: { hex: string; onClose: () => void }) {
    const dialog = useRef<HTMLDialogElement>(null);
    const sending = useRef(false);
    const loadingScope = useId();
    const user = useUser();
    const url = '/api/villages/' + encodeURIComponent(hex) + '/travel';
    const [options, setOptions] = useState<Options | null>(null);
    const [selected, setSelected] = useState<Candidate | null>(null);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const [revision, setRevision] = useState(0);

    useEffect(() => {
        const element = dialog.current;
        element?.showModal();
        return () => element?.close();
    }, []);

    useEffect(() => {
        if (!user) return;
        const controller = new AbortController();
        axios.get<Options>(url, { signal: controller.signal, loadingScope })
            .then(({ data }) => { if (!controller.signal.aborted) setOptions(data); })
            .catch(() => { if (!controller.signal.aborted) setError('候補を取得できませんでした。'); });
        return () => controller.abort();
    }, [user?.id, url, loadingScope, revision]);

    async function depart() {
        if (!selected || sending.current) return;
        sending.current = true;
        setBusy(true);
        try {
            const { data } = await axios.post(url + '/' + selected.id, {
                origin_id: selected.origin_id, seconds: selected.seconds,
            }, { loadingScope });
            useInitialDataStore.getState().setInitialData(data);
            onClose();
        } catch (cause) {
            const message = axios.isAxiosError(cause) ? cause.response?.data?.message : null;
            setError(message || '出発を確認できませんでした。候補を更新してください。');
            setSelected(null);
            setOptions(null);
        } finally {
            sending.current = false;
            setBusy(false);
        }
    }

    return (
        <dialog ref={dialog} aria-label="キャラクターの移動" onCancel={(event) => { event.preventDefault(); if (!sending.current) onClose(); }}
            className="m-auto max-h-[94dvh] w-[min(96vw,28rem)] overflow-auto border-0 bg-transparent p-4 backdrop:bg-white/25 backdrop:backdrop-blur-[4px]">
            <PanelFrame title={options ? options.village_name + 'への移動' : 'キャラクターの移動'}
                loadingScope={loadingScope} onClose={busy ? undefined : onClose}>
                <div className="space-y-3 px-3 py-3 text-sm">
                    {!user ? <p>キャラクターの移動にはログインしてください。</p> : selected ? (
                        <>
                            <p><CharacterName {...selected} />をこの村に移動させます。よろしいですか？</p>
                            <p>移動時間　{travelDuration(selected.seconds!)}</p>
                            <button type="button" className="world-primary-button" disabled={busy} onClick={depart}>出発する</button>
                            <button type="button" className="underline" disabled={busy} onClick={() => setSelected(null)}>選び直す</button>
                        </>
                    ) : options ? (
                        <>
                            <p>移動させたいキャラクターを選択してください</p>
                            {options.characters.length === 0 && <p>所有しているキャラクターがいません。</p>}
                            {options.characters.map((candidate) => (
                                <button type="button" key={candidate.id} disabled={candidate.unavailable !== null}
                                    onClick={() => setSelected(candidate)}
                                    className="flex w-full flex-wrap items-center justify-between gap-2 rounded border border-amber-200 bg-white/70 p-3 text-left disabled:opacity-60">
                                    <CharacterName {...candidate} />
                                    <span>{candidate.unavailable ?? `${candidate.steps}マス先・${travelDuration(candidate.seconds!)}`}</span>
                                </button>
                            ))}
                        </>
                    ) : !error && <p role="status">移動経路を確認しています…</p>}
                    {error && <div role="alert"><p>{error}</p><button type="button" className="underline"
                        onClick={() => { setError(''); setRevision(value => value + 1); }}>候補を更新</button></div>}
                </div>
            </PanelFrame>
        </dialog>
    );
}
