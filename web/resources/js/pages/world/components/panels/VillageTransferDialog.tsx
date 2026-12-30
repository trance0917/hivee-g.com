import DismissibleDialog from '@/components/DismissibleDialog';
import { useEffect, useId, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import axios from 'axios';
import { useInitialDataStore } from '@/stores/useInitialDataStore';
import PanelFrame from './PanelFrame';
import PanelGuide from '../guides/PanelGuide';
import { orderReference } from '../shop/shopTypes';
import TerritoryBonuses, { type TerrainBonus } from './TerritoryBonuses';
import VillageRecruitment, { type Recruitment } from './VillageRecruitment';
import { travelDuration } from './travelDuration';

type TransferPreview = {
    seconds: number; path: string[];
    origin_id: number; previous_transfer: string | null; cooldown_hours: number;
} & ({ founding_version: string; bonus_terrains: TerrainBonus[] } | ({ founding_version?: never } & Recruitment));
type Succession = {
    is_mayor: boolean;
    candidates: { id: number; text_id: string; name: string; contribution: number }[];
};

export default function VillageTransferDialog({ hex, name, onClose }: { hex: string; name: string; onClose: () => void }) {
    const dialog = useRef<HTMLDialogElement>(null);
    const sending = useRef(false);
    const [reference] = useState(orderReference);
    const [preview, setPreview] = useState<{ transfer: TransferPreview; succession: Succession } | null>(null);
    // 表示用の公開IDが確認中に変わっても、別の村人を指名しないよう固定IDで送る。
    const [successorId, setSuccessorId] = useState<number | null>(null);
    const [revision, setRevision] = useState(0);
    const [message, setMessage] = useState('');
    const [busy, setBusy] = useState(false);
    const loadingScope = useId();
    const url = '/api/villages/' + encodeURIComponent(hex) + '/transfer';

    useEffect(() => {
        const element = dialog.current;
        element?.showModal();
        return () => element?.close();
    }, []);

    useEffect(() => {
        const controller = new AbortController();
        const options = { loadingScope, signal: controller.signal };
        // 後任候補が取得できない状態で、意図せず自動交代のまま移籍しないようにする。
        Promise.all([
            axios.get<TransferPreview>(url, options),
            axios.get<Succession>('/api/villages/mayor/successors', options),
        ])
            .then(([transfer, succession]) => {
                if (!controller.signal.aborted) setPreview({ transfer: transfer.data, succession: succession.data });
            })
            .catch(error => {
                if (!controller.signal.aborted) setMessage(error.response?.data?.message || '移籍条件を取得できませんでした。');
            });
        return () => controller.abort();
    }, [url, loadingScope, revision]);

    async function confirm() {
        if (sending.current || !preview) return;
        sending.current = true;
        setBusy(true);
        setMessage('');
        try {
            // ボーナスは表示専用。開村時は確認した7マスの版だけを照合する。
            const { origin_id, previous_transfer, cooldown_hours, founding_version, seconds, path } = preview.transfer;
            const { data } = await axios.post(url, {
                origin_id, previous_transfer, cooldown_hours, founding_version, reference, seconds, path,
                successor_id: preview.succession.is_mayor ? successorId : null,
            }, { loadingScope });
            useInitialDataStore.getState().setInitialData(data);
            onClose();
        } catch (cause) {
            const response = axios.isAxiosError(cause) ? cause.response : undefined;
            // 候補の移籍などで条件が変わったら、候補一覧と移籍元を一緒に確認し直す。
            if ([404, 409, 422].includes(response?.status ?? 0)) setPreview(null);
            setMessage(response?.data?.errors?.successor_id?.[0] || response?.data?.message || '移籍の結果を確認できませんでした。もう一度お試しください。');
        } finally {
            sending.current = false;
            setBusy(false);
        }
    }

    const hours = preview?.transfer.cooldown_hours ?? 0;
    const period = hours % 24 === 0 ? hours / 24 + '日間' : hours + '時間';
    return createPortal(<DismissibleDialog ref={dialog} aria-label="所属村の移籍"
        onCancel={event => { event.preventDefault(); if (!sending.current) onClose(); }}
        className="pointer-events-auto fixed inset-0 m-auto max-h-[94dvh] w-[min(96vw,27rem)] border-0 bg-transparent p-3 backdrop:bg-white/35 backdrop:backdrop-blur-sm">
        {/* 移籍の確定前に、妖精だけを移す駐屯との違いを確認できる。 */}
        <PanelFrame scrollBody title="所属村の移籍" onClose={busy ? undefined : onClose} loadingScope={loadingScope}
            help={<PanelGuide topic="village" related={['travel', 'terrain']}/>}>
            <div className="space-y-3 px-3 py-3">
                {preview && <>
                    {preview.transfer.founding_version !== undefined ? <>
                        <p>「{name}」を中心に周囲6マスと合わせて開村し、移籍しますか？ あなたが最初の村長になります。</p>
                        <TerritoryBonuses bonuses={preview.transfer.bonus_terrains ?? []} />
                    </> : <>
                        <p>「{name}」に移籍しますか？</p>
                        {/* 地図で開いたときから変更されていても、直近の移籍確認に含まれる案内を使う。 */}
                        <VillageRecruitment village={preview.transfer} />
                    </>}
                    {/* 所属の変更時刻と、妖精が再び行動できる時刻は異なる。 */}
                    <div className="rounded-md border border-amber-800/25 bg-amber-50/70 p-3 text-sm">
                        <strong>妖精全員と移動　{travelDuration(preview.transfer.seconds)}</strong>
                        <p className="mt-1">出発と同時に所属村が変わります。到着まで妖精は行動できません。地図のあなたを押すと経路と残り時間がわかります。</p>
                    </div>
                    {hours > 0 && <p className="text-sm font-semibold text-red-800">移籍後{period}は、他の村へ移籍できません。</p>}
                    {preview.succession.is_mayor && (
                        <fieldset className="min-w-0 space-y-2 border-t border-amber-800/20 pt-3">
                            <legend className="pr-2 font-semibold">今の村の次の村長</legend>
                            {preview.succession.candidates.length ? <>
                                <select aria-label="次の村長" className="w-full min-w-0 rounded-sm border border-amber-800/35 bg-white/70 p-2"
                                    value={successorId ?? ''} onChange={event => setSuccessorId(event.target.value ? Number(event.target.value) : null)} disabled={busy}>
                                    <option value="">自動で選ぶ</option>
                                    {preview.succession.candidates.map(person => <option key={person.id} value={person.id}>
                                        {person.name || '名前未設定'}{person.text_id ? '（@' + person.text_id + '）' : ''}・{person.contribution.toLocaleString('ja-JP')} pt
                                    </option>)}
                                </select>
                                <p className="text-sm text-stone-700">自動の場合は、移籍時に精霊樹への熟練度貢献が最も高い村人が引き継ぎます。同点なら在籍の長い順です。</p>
                            </> : <p className="text-sm text-stone-700">移籍後、村人が0人のまま7日経つと廃村になり、村名・村旗・精霊樹・村チャットなどが消えます。期限までに誰かが入村すると村は存続します。</p>}
                        </fieldset>
                    )}
                </>}
                {message && <p role="alert" className="text-sm text-red-800">{message}</p>}
                {!message && !preview && <p role="status">移籍条件を確認中…</p>}
                <div className="flex flex-wrap justify-end gap-2">
                    <button type="button" disabled={busy} onClick={onClose} className="rounded border border-amber-800/35 px-3 py-1.5">
                        {preview ? 'キャンセル' : '閉じる'}
                    </button>
                    {preview && <button type="button" disabled={busy} onClick={confirm} className="world-primary-button">
                        {preview.transfer.founding_version ? '開村して移籍する' : '移籍する'}
                    </button>}
                    {message && !preview && <button type="button" className="world-primary-button" onClick={() => {
                        setSuccessorId(null);
                        setMessage('');
                        setRevision(value => value + 1);
                    }}>条件を再確認</button>}
                </div>
            </div>
        </PanelFrame>
    </DismissibleDialog>, document.body);
}
