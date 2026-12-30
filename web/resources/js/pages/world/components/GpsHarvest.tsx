import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { useWorldMapController } from '../context/WorldMapContext';
import type { GpsFix } from '../map/gpsHarvestView';
import './GpsHarvest.css';
import SocialDialog from './social/SocialDialog';
import PanelGuide from './guides/PanelGuide';
import { ItemImage } from './panels/VillageHarvestItems';
import { rarities, type ItemRarity } from './itemRarity';
import {
    getHarvestStatus, localHarvest, harvestError,
    type HarvestPreview, type HarvestReceipt, type HarvestStatus, type LocalItem,
} from './gpsHarvestApi';

const time = new Intl.DateTimeFormat('ja-JP', { timeZone: 'Asia/Tokyo', month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit' });

function Thumbnail({ item, special }: { item: LocalItem; special: boolean }) {
    // 地形と村独自枠の画像が未制作のときも、村詳細と同じ代替画像を使う。
    return <span data-rarity={item.rarity} className={'item-rarity-frame relative grid size-11 shrink-0 place-items-center rounded border p-0.5 ' + rarities[item.rarity].frame}>
        <ItemImage item={{ ...item, source: special ? 'village' : 'terrain', specialty: null }} />
        {special && <span className="village-unique-badge" aria-hidden="true">★</span>}
    </span>;
}

function LocalPreview({ site }: { site: HarvestPreview }) {
    return <div className="space-y-3">
        <div className="rounded-lg border border-[#c8b489]/60 bg-[#fffbef] px-3 py-2">
            <div className="flex flex-wrap items-baseline justify-between gap-x-2">
                <h3 className="text-lg font-bold break-all text-[#4d3622]">{site.name}</h3>
                {site.terrain_name !== site.name && <span className="text-sm">{site.terrain_name}</span>}
            </div>
            <p className="text-xs text-stone-600">現在地のマス　{site.hex_id}</p>
            <dl className="mt-2 grid grid-cols-2 gap-2 border-t border-amber-900/15 pt-2 text-center">
                <div><dt>個人の熟練度</dt><dd className="font-bold text-emerald-800">{site.personal_bps / 100}%</dd></div>
                <div><dt>精霊樹の熟練度</dt><dd className="font-bold text-emerald-800">{site.tree_bps / 100}%</dd></div>
            </dl>
            <p className="mt-1 text-xs text-stone-600">各熟練度と同じ確率で、さらに1個ずつ収穫できます。</p>
        </div>
        {site.special_items.length > 0 && <section>
            <h3 className="mb-1 font-semibold text-[#70471f]">村独自アイテムの追加抽選</h3>
            <ul className="max-h-36 space-y-1 overflow-y-auto overscroll-contain">
                {site.special_items.map(item => <li key={item.code + '/' + item.rarity} className="flex items-center gap-2">
                    <Thumbnail item={item} special />
                    <div className="min-w-0 break-all">{item.name}<div className="text-xs text-stone-600">{rarities[item.rarity].label}</div></div>
                </li>)}
            </ul>
            <p className="mt-1 text-xs text-stone-600">当たると1個追加。収穫時の在庫により変わります。</p>
        </section>}
        {site.warehouse_full && <p role="alert" className="text-red-800">倉庫がいっぱいです。空きを作ってから再度お試しください。</p>}
    </div>;
}

function Receipt({ data, fresh }: { data: HarvestReceipt; fresh: boolean }) {
    return <section className="border-t border-amber-900/15 pt-3">
        <h3 className="font-bold text-[#70471f]">{fresh ? '収穫物を倉庫に届けました' : '前回の収穫'}</h3>
        <div className="mb-2 flex flex-wrap justify-between gap-x-2 text-xs text-stone-700">
            <span className="break-all">{data.name}{data.name !== data.terrain_name && '（' + data.terrain_name + '）'}</span>
            <time dateTime={data.harvested_at}>{time.format(new Date(data.harvested_at))}</time>
        </div>
        <ul className="space-y-1.5">
            {data.rewards.map((item, i) => <li key={i} className="flex items-center gap-2">
                <Thumbnail item={{ ...item, category_code: item.category }} special={item.village_bonus} />
                <div className="min-w-0 grow break-all">
                    <div>{item.name}{item.is_new && <span className="ml-1 text-xs text-rose-800">初収穫</span>}</div>
                    {/* 通常の追加収穫と宝箱を区別する。 */}
                    <p className="text-xs text-stone-600">{rarities[item.rarity].label}・{item.treasure ? '宝箱「'+item.treasure+'」発見！' : item.village_bonus ? '村独自' :
                        item.mastery_bonus === 'tree' ? '精霊樹の熟練ボーナス' : item.mastery_bonus === 'personal' ? '個人の熟練ボーナス' : '基本収穫'}</p>
                </div>
                <strong className="tabular-nums">×{item.quantity}</strong>
            </li>)}
        </ul>
        <div className="mt-3 flex flex-wrap justify-between gap-x-2 rounded bg-emerald-50/80 px-2 py-2 text-xs text-emerald-900">
            <span>個人熟練度 ＋{data.personal_gain_bps / 100}pt</span>
            <span>精霊樹熟練度 ＋{data.tree_gain_bps / 100}pt</span>
        </div>
    </section>;
}

// 表示はサーバーの残り時間から進め、別端末での収穫も含めて次の測位・確定時に再確認する。
function useTimers(snapshot: { data: HarvestStatus; received: number } | null) {
    const [clock, setClock] = useState(Date.now);
    const remaining = (until?: string | null) => {
        if (!snapshot || !until) return 0;
        const elapsed = Math.max(0, clock - snapshot.received);
        return Math.max(0, Math.ceil((Date.parse(until) - Date.parse(snapshot.data.server_time) - elapsed) / 1000));
    };
    const other = remaining(snapshot?.data.next_available_at);
    const here = Math.max(other, remaining(snapshot?.data.cell_available_at));
    const running = here > 0;
    useEffect(() => {
        if (!running) return;
        const tick = () => setClock(Date.now());
        const timer = window.setInterval(tick, 1000);
        document.addEventListener('visibilitychange', tick);
        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', tick);
        };
    }, [running]);
    return { here, other };
}

function duration(seconds: number) {
    return [Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60]
        .map(n => String(n).padStart(2, '0')).join(':');
}

function HarvestPin() {
    return <svg width="25" height="25" viewBox="0 0 24 24" fill="none" stroke="currentColor"
        strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
        <path d="M20 10c0 5-8 12-8 12s-8-7-8-12a8 8 0 1 1 16 0Z"/>
        <path d="M8 14c2-4 4-4 7-7M9 12c-1-4 2-5 7-6 0 5-2 8-7 6Z"/>
    </svg>;
}

export function GpsHarvestButton({ onClick }: { onClick: () => void }) {
    return <button type="button" className="gps-launch" aria-haspopup="dialog" onClick={onClick}>
        <HarvestPin/>GPS収穫
    </button>;
}

type Props = { owner: number; close: () => void; onReceipt: (value: string) => void };

// 確定結果は地点IDを含まない。再測位で別マスになった場合だけ新しいプレビューが返る。
function isPreview(data: HarvestStatus): data is HarvestPreview {
    return 'hex_id' in data;
}

export default function GpsHarvest({ owner, close, onReceipt }: Props) {
    const { ready, startGps } = useWorldMapController();
    const dialog = useRef<HTMLDialogElement>(null);
    const space = useRef<HTMLDivElement>(null);
    const dot = useRef<HTMLDivElement>(null);
    const outline = useRef<SVGPolygonElement>(null);
    const view = useRef<ReturnType<typeof startGps>>(undefined);
    const [fix, setFix] = useState<GpsFix>();
    const [snapshot, setSnapshot] = useState<{ data: HarvestStatus; received: number } | null>(null);
    const [preview, setPreview] = useState<HarvestPreview | null>(null);
    const [detail, setDetail] = useState<'info' | 'receipt' | null>(null);
    const [busy, setBusy] = useState('現在地を確認しています…');
    const [error, setError] = useState('');
    const active = useRef<AbortController | null>(null);
    const committing = useRef(false);
    const { here, other } = useTimers(snapshot);
    const status = snapshot?.data;
    const hex = preview?.hex_id;

    // 地図は元のインスタンスを利用。透明なダイアログで、背景のマスへの誤タップを防ぐ。
    useLayoutEffect(() => {
        const node = dialog.current!;
        node.showModal();
        return () => node.close();
    }, []);
    useLayoutEffect(() => {
        if (!ready) return;
        const handle = startGps({ space: space.current!, dot: dot.current!, outline: outline.current! });
        view.current = handle;
        return () => { handle?.close(); view.current = undefined; };
    }, [ready, startGps]);
    useLayoutEffect(() => {
        if (fix && ready) view.current?.focus(fix, hex);
    }, [fix, hex, ready]);

    const run = useCallback(async (step: 'status' | 'locate' | 'harvest', target?: string) => {
        // 画面の更新前の連打と、閉じたダイアログから遅れて届く応答を除外する。
        if (active.current) return;
        const controller = new AbortController();
        active.current = controller;
        const signal = controller.signal;
        // 測位できないときでも「収穫情報」から前回の結果を読み、戻ったときに再測位の理由を残す。
        if (step !== 'status') setError('');
        setBusy(step === 'status' ? '収穫状況を確認しています…' : '現在地を確認しています…');
        let measured: GpsFix | undefined;
        try {
            const data = step === 'status' ? await getHarvestStatus(owner, signal)
                : await localHarvest(owner, signal, target, point => { measured = point; }, () => {
                    committing.current = true;
                    setBusy('収穫しています…');
                });
            if (signal.aborted) return;
            setSnapshot({ data, received: Date.now() });
            if (measured) setFix(measured);
            if (data.last_result) onReceipt(data.last_result.harvested_at);
            if (isPreview(data)) {
                setPreview(data);
                if (target) setError('現在地のマスが変わりました。新しい青枠を確認してください。');
            } else {
                // 収穫後に情報欄を開き直しても、今回の実増分を反映した熟練度を表示する。
                const receipt = data.last_result;
                if (step === 'harvest' && receipt) setPreview(site => site && ({
                    ...site,
                    personal_bps: site.personal_bps + receipt.personal_gain_bps,
                    tree_bps: site.tree_bps + receipt.tree_gain_bps,
                }));
                setDetail(step === 'harvest' ? 'receipt' : 'info');
            }
        } catch (cause) {
            if (signal.aborted) return;
            // 対象外なら点だけ表示。確定時の通信切断や別端末での受取後に、同じ操作を自動再送しない。
            setPreview(null);
            setFix(measured);
            setSnapshot(null);
            setError(harvestError(cause));
        } finally {
            if (!signal.aborted) {
                active.current = null;
                committing.current = false;
                setBusy('');
            }
        }
    }, [owner, onReceipt]);

    useEffect(() => {
        void run('locate');
        return () => { active.current?.abort(); active.current = null; };
    }, [run]);
    function dismiss() {
        if (!committing.current) { active.current?.abort(); close(); }
    }

    return <dialog className="gps-dialog" ref={dialog} aria-label="GPS収穫"
        onCancel={event => { event.preventDefault(); dismiss(); }}>
        <div className="gps-map-space" ref={space} aria-hidden="true">
            <svg className="gps-cell"><polygon ref={outline} visibility={hex ? 'visible' : 'hidden'} /></svg>
            <div className="gps-dot" ref={dot} hidden={!fix || !ready} />
        </div>
        <div className="gps-sheet">
            <header>
                <HarvestPin/>
                <h2>GPS収穫</h2>
                {/* 解説自体は位置情報の再取得や収穫を行わない。 */}
                <PanelGuide topic="gps" related={['mastery', 'storage']}/>
                <button className="gps-info" type="button" disabled={!!busy}
                    onClick={() => status ? setDetail('info') : void run('status')}>収穫情報</button>
                <button type="button" className="gps-close" aria-label="閉じる" disabled={committing.current} onClick={dismiss}>×</button>
            </header>
            <div className="gps-place" role="status">
                {busy || (!ready && !error ? '地図を準備しています…' : preview && <>
                    <strong>{preview.name}{preview.name !== preview.terrain_name && '（' + preview.terrain_name + '）'}</strong>
                    {fix && <span>測位精度 ±{Math.ceil(fix.accuracy)}m</span>}
                </>)}
            </div>
            {error && <p role="alert">{error}</p>}
            {preview && <>
                <dl className="gps-times">
                    <div><dt>このマス</dt><dd>{here ? duration(here) : '待ち時間なし'}</dd></div>
                    <div><dt>別のマス（最短）</dt><dd>{other ? duration(other) : '待ち時間なし'}</dd></div>
                </dl>
                {!busy && here > 0 && !other && !preview.warehouse_full &&
                    <p className="mt-2 text-center text-xs text-emerald-900">移動したら「再測位」で今いるマスを確認できます。</p>}
                {preview.warehouse_full && <p role="alert">倉庫に空きを作ってから再度お試しください。</p>}
            </>}
            <div className="gps-actions">
                <button type="button" disabled={!!busy} onClick={() => void run('locate')}>再測位</button>
                <button type="button" className="world-primary-button" disabled={!ready || !!busy || !preview || preview.warehouse_full || !!here}
                    onClick={() => void run('harvest', hex)}>ここで収穫する</button>
            </div>
        </div>
        {detail && status && <SocialDialog compact title={detail === 'receipt' ? '収穫完了' : 'GPS収穫の情報'} close={() => setDetail(null)}>
            <div className="space-y-3 text-[#473925]">
                {detail === 'info' && <>
                    {preview && <LocalPreview site={preview} />}
                    <p>同じマスでは3時間後、別のマスでは最短5分後に収穫できます。移動したら「再測位」で青枠を更新しましょう。</p>
                    <p>基本の1個に熟練度と村独自の抽選を加えて最大4個。隠し宝箱は別枠です。</p>
                    {/* 測位値と、熟練度のために残るマス単位の記録を区別して伝える。 */}
                    <p className="text-xs text-stone-700">確認と収穫のときだけ現在地を送信します。緯度・経度は保存せず、収穫したマスに熟練度と待ち時間を記録します。現地収穫だけで訪れたマスは、他の人の手帳には表示されません。</p>
                    <details className="text-xs text-stone-700">
                        <summary className="cursor-pointer py-1">{preview ? '通常の収穫品の抽選確率' : '通常の収穫品の基本確率'}</summary>
                        {/* 実際の抽選と同じGPS用設定を表示し、村の追加抽選とは混ぜない。 */}
                        {preview && preview.terrain_bonus_percent > 0 &&
                            <p className="mt-1 text-emerald-800">所属村の地形ボーナス　{preview.terrain_name}のレア以上＋{preview.terrain_bonus_percent}% 適用済み</p>}
                        <p className="mt-1">{(Object.keys(rarities) as ItemRarity[])
                            .map(key => rarities[key].label + ' ' + (preview?.drop_rates ?? status.drop_rates)[key] + '%').join('・')}</p>
                    </details>
                </>}
                {status.last_result && <Receipt data={status.last_result} fresh={detail === 'receipt'} />}
            </div>
        </SocialDialog>}
    </dialog>;
}
