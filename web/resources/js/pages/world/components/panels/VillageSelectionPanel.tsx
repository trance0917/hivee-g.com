import DismissibleDialog from '@/components/DismissibleDialog';
import { useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import axios from 'axios';
import { useInitialDataStore } from '@/stores/useInitialDataStore';
import CharacterCreationModal from './CharacterCreationModal';
import { firstFairyDraft, rememberFirstFairy, type FirstFairy } from './firstFairy';
import PanelFrame from './PanelFrame';
import PanelGuide from '../guides/PanelGuide';
import TerritoryBonuses, { type TerrainBonus } from './TerritoryBonuses';
import VillageRecruitment, { type Recruitment } from './VillageRecruitment';
import './VillageSelectionPanel.css';

export type VillagePick = { hex: string; kind: 'join' | 'found' };

type SelectionProps = {
    owner: number;
    needsFairy: boolean;
    candidate: VillagePick | null;
    picking: boolean;
    showMap: () => void;
    showGuide: () => void;
};

type VillageCandidate = {
    hex_id: string;
    name: string;
    terrain_name: string;
    residents_count: number;
    level: number;
    mayor_name: string | null;
    founded_at: string | null;
    disbands_at: string | null;
    bonus_terrains: TerrainBonus[];
    cells: string[];
} & ({ kind: 'join' } & Recruitment | { kind: 'found'; version: string });

/** 地図の操作はWorldMapに任せ、未所属の間だけ村選択の案内と確認を表示する。 */
export default function VillageSelectionPanel({ owner, needsFairy, candidate, picking, showMap, showGuide }: SelectionProps) {
    // 所属だけ未設定の既存利用者には、新たな妖精を作成させない。
    const [draft, setDraft] = useState(() => needsFairy ? firstFairyDraft(owner) : null);
    const [editing, setEditing] = useState(false);
    if (needsFairy && (!draft || editing)) {
        return <CharacterCreationModal draft={draft} onChoose={fairy => {
            rememberFirstFairy(owner, fairy);
            setDraft(fairy);
            setEditing(false);
        }} />;
    }

    // 確認フレーム右上の「×」で村を選び直したときは、同じ案内を繰り返さない。
    if (!picking) return <VillageGuide showMap={showMap} edit={needsFairy ? () => setEditing(true) : undefined} />;
    if (candidate) return <VillageConfirmation key={candidate.hex} owner={owner} {...candidate} draft={needsFairy ? draft : null} onCancel={showMap} />;
    return (
        <div className="village-map-key" aria-label="村選びの凡例">
            {/* 川や森の地形色と区別できるよう、選べるマスの縁と光を案内する。 */}
            <span className="village-key-join">青い縁・入村</span>
            <span className="village-key-found">緑の光・開村</span>
            <button type="button" onClick={showGuide}>案内</button>
        </div>
    );
}

// dialogはモーダル操作と配置を担当し、余白の内側にPanelFrameの外周装飾まで収める。
// 背後の地図には、ログインモーダルと同じ白25%と4pxのぼかしをかける。
function VillageGuide({ showMap, edit }: { showMap: () => void; edit?: () => void }) {
    const introDialog = useRef<HTMLDialogElement>(null);
    // 初回描画前にモーダルを開き、案内を読んでいる間は背後の地図操作を止める。
    useLayoutEffect(() => {
        const dialog = introDialog.current;
        dialog?.showModal();
        return () => dialog?.close();
    }, []);
    return (
        <dialog ref={introDialog} aria-labelledby="village-selection-guide" onCancel={event => event.preventDefault()}
            className="village-choice village-intro m-auto backdrop:bg-white/25 backdrop:backdrop-blur-[4px]">
            <PanelFrame scrollBody isCenterDecoration>
                <div className="px-3 py-5 text-center sm:px-6">
                    {/* 村を決める前でも、参加した後の流れを確認できる。 */}
                    <div className="flex items-center justify-center">
                        <h2 id="village-selection-guide" className="text-xl font-semibold text-amber-950">はじまりの村を選びましょう</h2>
                        <PanelGuide topic="start" related={['village', 'offering']}/>
                    </div>
                    <div className="village-intro-paths">
                        <section className="village-key-join">
                            <img alt="" src="/assets/images/trees/stage-10.webp" />
                            <div>
                                <h3>今ある村に入る</h3>
                                <p><strong>青い縁のマス</strong>から仲間のいる村へ。力を合わせて精霊樹を育てましょう。</p>
                            </div>
                        </section>
                        <section className="village-key-found">
                            <img alt="" src="/assets/images/trees/stage-1.webp" />
                            <div>
                                <h3>新しく村を開く</h3>
                                <p><strong>緑に光るマス</strong>を中心に、周りの6マスと一緒に村を開きます。あなたが最初の村長です。</p>
                            </div>
                        </section>
                    </div>
                    <p className="text-sm text-stone-700">同じ地図で両方を探せます。村を決めた後も移籍できます。</p>
                    <div className="mx-auto mt-4 max-w-72">
                        <button type="button" onClick={showMap} className="world-primary-button">地図で村を探す</button>
                    </div>
                    {edit && <button type="button" className="mt-2 py-2 text-sm underline underline-offset-4" onClick={edit}>妖精を選び直す</button>}
                </div>
            </PanelFrame>
        </dialog>
    );
}

type ConfirmProps = VillagePick & { owner: number; draft: FirstFairy | null; onCancel: () => void };

function VillageConfirmation({ owner, hex, kind, draft, onCancel }: ConfirmProps) {
    // 確認画面ごとのIDで、村情報の取得と入村を同じフレームに表示する。
    const loadingScope = useId();
    const dialog = useRef<HTMLDialogElement>(null);
    const submitting = useRef(false);
    const [village, setVillage] = useState<VillageCandidate | null>(null);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const [unavailable, setUnavailable] = useState(false);
    const setInitialData = useInitialDataStore(state => state.setInitialData);
    const url = '/api/villages/' + encodeURIComponent(hex);
    const founding = village?.kind === 'found';

    useEffect(() => {
        const element = dialog.current;
        element?.showModal();
        const controller = new AbortController();
        // 確認画面を閉じた後に、古い候補の取得結果が表示されるのを防ぐ。
        axios.get<VillageCandidate>(url + '/selection', { signal: controller.signal, loadingScope })
            .then(({ data }) => {
                if (controller.signal.aborted) return;
                // クリックと確認の間に開村された土地では、別の操作を提案せず候補を取り直す。
                if (data.kind !== kind || data.hex_id !== hex) {
                    setError('村の範囲が変わりました。地図に戻って選び直してください。');
                    return;
                }
                setVillage(data);
            })
            .catch(cause => {
                if (controller.signal.aborted) return;
                setError(axios.isAxiosError(cause) && [404, 409, 422].includes(cause.response?.status ?? 0)
                    ? 'この場所は選択できなくなりました。地図に戻って選び直してください。'
                    : '村の情報を取得できませんでした。地図に戻って選び直してください。');
            });
        return () => { controller.abort(); element?.close(); };
    }, [url, loadingScope, hex, kind]);

    async function confirm() {
        // 確定ボタンを押すまでは所属を保存しない。二重クリックは送信前に止める。
        if (submitting.current || !village || unavailable) return;
        submitting.current = true;
        setBusy(true);
        setError('');
        try {
            // 開村の直前に別の村が土地を使っても、意図せずその村へ入村しない。
            const payload = village.kind === 'found' ? { version: village.version } : undefined;
            const { data } = await axios.post(url + (founding ? '/found' : '/join'), payload, { loadingScope });
            if (useInitialDataStore.getState().user?.id !== owner || data.user?.id !== owner) return;
            if (draft && !data.characters.length && !data.pending_character) {
                try {
                    const created = await axios.post('/api/characters', draft, { loadingScope });
                    if (useInitialDataStore.getState().user?.id !== owner || created.data.user?.id !== owner) return;
                    rememberFirstFairy(owner, null);
                    setInitialData(created.data);
                    return;
                } catch {
                    // 所属は確定済み。妖精作成だけを仮入力済みのフォームから再開し、開村を再送しない。
                    if (useInitialDataStore.getState().user?.id !== owner) return;
                }
            } else {
                rememberFirstFairy(owner, null);
            }
            setInitialData(data);
        } catch (cause) {
            const response = axios.isAxiosError(cause) ? cause.response : undefined;
            if (response && [404, 409, 422].includes(response.status)) {
                // 確認後に地形設定が変わった場合も、候補名を残して選び直せるようにする。
                setUnavailable(true);
                setError(response.status !== 404 && response.data?.message
                    || 'この場所は選択できなくなりました。地図に戻って選び直してください。');
            } else {
                setError((founding ? '開村' : '入村') + 'の結果を確認できませんでした。もう一度お試しください。');
            }
        } finally {
            submitting.current = false;
            setBusy(false);
        }
    }

    const title = village ? (founding ? '新しく村を開く' : village.name) : '村の選択';
    return (
        <DismissibleDialog ref={dialog} aria-label={title}
            onCancel={event => { event.preventDefault(); if (!submitting.current) onCancel(); }}
            className="village-choice village-confirm backdrop:bg-stone-900/5">
            {/* 入村を送信している間だけ、フレームの閉じる操作を止める。 */}
            <PanelFrame scrollBody isCenterDecoration title={title} onClose={busy ? undefined : onCancel} loadingScope={loadingScope}
                help={<PanelGuide topic="village" related={['terrain', 'start']}/>}>
                <div className="px-3 pb-3 text-sm">
                    {village && <VillageSummary village={village} />}
                    {!village && !error && <p role="status" className="my-4">村を確認しています…</p>}
                    {error && <p role="alert" className="my-3 text-red-800">{error}</p>}
                    <div className="mt-3 flex items-center gap-3">
                        <button type="button" className="shrink-0 py-2 text-stone-700 underline underline-offset-4" disabled={busy} onClick={onCancel}>地図に戻る</button>
                        {village && !unavailable && <button type="button" disabled={busy} onClick={confirm} className="world-primary-button">
                            {busy ? '登録中…' : founding ? 'ここに開村する' : 'この村に入村する'}
                        </button>}
                    </div>
                </div>
            </PanelFrame>
        </DismissibleDialog>
    );
}

function VillageSummary({ village }: { village: VillageCandidate }) {
    const founding = village.kind === 'found';
    return <>
        {founding ? (
            <p className="leading-relaxed">中心地は<strong>{village.terrain_name}</strong>。周りの6マスを合わせた土地で、あなたが最初の村長になります。</p>
        ) : (
            <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5 [&_dd]:break-all [&_dt]:text-stone-600">
                <dt>精霊樹</dt><dd>Lv.{village.level}</dd>
                <dt>村人</dt><dd>{village.residents_count.toLocaleString('ja-JP')} 人</dd>
                <dt>村長</dt><dd>{village.mayor_name ?? '不在'}</dd>
                {village.founded_at && <><dt>開村日</dt><dd>{new Date(village.founded_at).toLocaleDateString('ja-JP', {timeZone: 'Asia/Tokyo'})}</dd></>}
                {/* 期限内の入村で今の精霊樹を引き継げる。 */}
                {village.disbands_at && <><dt>廃村予定</dt><dd className="text-amber-900">
                    {new Date(village.disbands_at).toLocaleString('ja-JP', {timeZone: 'Asia/Tokyo'})}（日本時間）。期限前に入村すると村長として引き継げます。
                </dd></>}
            </dl>
        )}
        {/* 初回の村選びでは既存村だけに村長の案内を添える。 */}
        {!founding && <VillageRecruitment village={village} />}
        {/* 周囲の地形・マス数・補正は確定処理と同じサーバーの集計を使う。 */}
        <TerritoryBonuses bonuses={village.bonus_terrains} />
    </>;
}
