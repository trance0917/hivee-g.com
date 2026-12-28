import { useEffect, useId, useRef, useState } from 'react';
import axios from 'axios';
import { useInitialDataStore, useUser } from '@/stores/useInitialDataStore';
import PanelFrame from './PanelFrame';
import PanelGuide from '../guides/PanelGuide';
import CharacterName from './CharacterName';
import { travelDuration } from './travelDuration';
import { useWorldMapController } from '../../context/WorldMapContext';
import './CharacterTravelModal.css';

// 選択制限の直線距離と実際に歩くマス数を区別する。
type Candidate = { id: number; name: string; level: number; specialty: 1 | 2; origin_id: number; distance:number|null; home_distance: number|null; range:number; steps: number | null; seconds: number | null; path: string[] | null; unavailable: string | null };
type Options = { village_name: string; characters: Candidate[] };

export default function CharacterTravelModal({ hex, initialFairy, returnHome = false, onClose, onReselectDestination }: {
    hex: string; initialFairy?: number; returnHome?: boolean; onClose: () => void; onReselectDestination: (fairy: number) => void;
}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const sending = useRef(false);
    const loadingScope = useId();
    const user = useUser();
    const isHomeDestination = returnHome || hex === user?.village?.hex_id;
    const { ready, previewTravelRoute } = useWorldMapController();
    const url = '/api/villages/' + encodeURIComponent(hex) + '/travel';
    const [options, setOptions] = useState<Options | null>(null);
    const [selected, setSelected] = useState<Candidate | null>(null);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const [revision, setRevision] = useState(0);

    useEffect(() => {
        const element = dialog.current;
        // 地図にも入力を渡せる小窓として開く。閉じる操作は送信中ガードを通す。
        element?.show();
        return () => element?.close();
    }, []);

    useEffect(() => {
        if (ready && selected?.path && dialog.current) return previewTravelRoute(selected.path, dialog.current);
    }, [ready, selected, previewTravelRoute]);

    useEffect(() => {
        if (!user) return;
        const controller = new AbortController();
        axios.get<Options>(url, { signal: controller.signal, loadingScope })
            .then(({ data }) => { if (controller.signal.aborted) return;
                setOptions(data);
                if (initialFairy !== undefined) {
                    const fairy = data.characters.find(candidate => candidate.id === initialFairy);
                    if (fairy && fairy.unavailable === null) setSelected(fairy);
                    else setError(fairy?.unavailable ?? 'この妖精は現在移動できません。');
                } })
            .catch(cause => {
                if (controller.signal.aborted) return;
                const reason = axios.isAxiosError(cause) && cause.response?.status === 422 ? cause.response.data?.message : null;
                setError(reason || '候補を取得できませんでした。');
            });
        return () => controller.abort();
    }, [user?.id, url, loadingScope, revision, initialFairy]);

    function reselect() {
        if (sending.current) return;
        if (initialFairy !== undefined) onReselectDestination(initialFairy);
        else setSelected(null);
    }

    async function depart() {
        if (!selected || sending.current) return;
        sending.current = true;
        setBusy(true);
        try {
            const { data } = await axios.post(url + '/' + selected.id, {
                origin_id: selected.origin_id, seconds: selected.seconds, path: selected.path, return_home: isHomeDestination,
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
        <dialog ref={dialog} closedby="closerequest" aria-label="キャラクターの移動" onCancel={(event) => { event.preventDefault(); if (!sending.current) onClose(); }}
            data-route-preview={selected ? 'true' : undefined}
            className="character-travel-dialog fixed inset-0 z-40 m-auto h-fit max-h-[94dvh] w-[min(96vw,28rem)] border-0 bg-transparent p-4">
            <PanelFrame scrollBody title={options ? options.village_name + 'への移動' : 'キャラクターの移動'}
                // 所属村への帰還では、荷物の扱いを先に説明する。
                help={isHomeDestination ? <PanelGuide topic="storage" related={['travel', 'results']}/>
                    : <PanelGuide topic="travel" related={['village', 'storage']}/>}
                loadingScope={loadingScope} onClose={busy ? undefined : onClose}>
                <div className="space-y-3 px-3 py-3 text-sm">
                    {!user ? <p>キャラクターの移動にはログインしてください。</p> : selected ? (
                        <>
                            <p><CharacterName {...selected} />{isHomeDestination ? 'を所属村へ帰還させますか？' : 'をこの村に移動させます。よろしいですか？'}</p>
                            {/* 駐屯地を移すときは、所属村と現在地の両方から範囲を確認できる。 */}
                            <p>駐屯地から直線 {selected.distance}マス{isHomeDestination ? '（帰還は制限なし）' : ' ／ 上限 '+selected.range+'マス'}</p>
                            {!isHomeDestination && selected.home_distance != null && <p>所属村から直線 {selected.home_distance}マス ／ 上限 {selected.range}マス</p>}
                            <p>経路 {selected.steps}マス　·　移動時間　{travelDuration(selected.seconds!)}</p>
                            <button type="button" className="world-primary-button" disabled={busy} onClick={depart}>{isHomeDestination ? '帰還する' : '出発する'}</button>
                        </>
                    ) : options && initialFairy === undefined ? (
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
                    {user && !returnHome && (selected || (initialFairy !== undefined && error)) &&
                        <button type="button" className="underline" disabled={busy} onClick={reselect}>選び直す</button>}
                </div>
            </PanelFrame>
        </dialog>
    );
}
