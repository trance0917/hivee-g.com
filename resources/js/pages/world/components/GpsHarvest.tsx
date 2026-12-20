import { useCallback, useEffect, useRef, useState } from 'react';
import SocialDialog from './social/SocialDialog';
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

// 表示はサーバーの残り時間から進め、期限に達したら別端末での収穫も含めて再確認する。
function Countdown({ until, serverTime, refresh }: { until: string; serverTime: string; refresh: () => void }) {
    const [remaining, setRemaining] = useState(() => Math.ceil((Date.parse(until) - Date.parse(serverTime)) / 1000));
    useEffect(() => {
        const deadline = Date.now() + Date.parse(until) - Date.parse(serverTime);
        const timer = window.setInterval(() => {
            const seconds = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
            setRemaining(seconds);
            if (!seconds) {
                window.clearInterval(timer);
                refresh();
            }
        }, 1000);
        return () => window.clearInterval(timer);
    }, [until, serverTime, refresh]);
    return <div className="rounded-lg bg-[#f5ecd7] p-3 text-center">
        <p>次の現地収穫まで</p>
        <p className="text-2xl font-bold tabular-nums text-[#70471f]">{Math.floor(remaining / 3600)}時間{Math.floor(remaining / 60) % 60}分{remaining % 60}秒</p>
        <p className="text-xs text-stone-700"><time dateTime={until}>{time.format(new Date(until))}</time>（日本時間）から収穫できます。</p>
    </div>;
}

type Props = { owner: number; close: () => void; onReceipt: (value: string) => void };

export default function GpsHarvest({ owner, close, onReceipt }: Props) {
    const [status, setStatus] = useState<HarvestStatus | null>(null);
    const [preview, setPreview] = useState<HarvestPreview | null>(null);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState('');
    const [fresh, setFresh] = useState(false);
    const active = useRef<AbortController | null>(null);
    const committing = useRef(false);

    const run = useCallback(async (step: 'status' | 'locate' | 'harvest', hex?: string) => {
        // 画面の更新前の連打と、閉じたダイアログから遅れて届く応答を除外する。
        if (active.current) return;
        const controller = new AbortController();
        active.current = controller;
        const signal = controller.signal;
        setError('');
        setBusy(step === 'status' ? '収穫状況を確認しています…' : '現在地を確認しています…');
        try {
            const data = step === 'status' ? await getHarvestStatus(owner, signal)
                : await localHarvest(owner, signal, hex, () => {
                    committing.current = true;
                    setBusy('収穫しています…');
                });
            if (signal.aborted) return;
            if ('hex_id' in data) {
                setPreview(data);
                return;
            }
            setPreview(null);
            setStatus(data);
            setFresh(step === 'harvest');
            if (data.last_result) onReceipt(data.last_result.harvested_at);
        } catch (cause) {
            if (signal.aborted) return;
            setPreview(null);
            setError(harvestError(cause));
            // 確定時の通信切断や別端末での受取後に、同じ操作を自動再送しない。
            if (committing.current || step === 'status') setStatus(null);
        } finally {
            if (!signal.aborted) {
                active.current = null;
                committing.current = false;
                setBusy('');
            }
        }
    }, [owner, onReceipt]);

    const refresh = useCallback(() => { void run('status'); }, [run]);
    useEffect(() => {
        refresh();
        return () => { active.current?.abort(); active.current = null; };
    }, [refresh]);

    return <SocialDialog title="現地収穫" compact close={() => {
        if (!committing.current) { active.current?.abort(); close(); }
    }}>
        <div className="space-y-3 text-[#473925]">
            {status?.next_available_at ? <Countdown until={status.next_available_at} serverTime={status.server_time} refresh={refresh} />
                : status && <>
                    {preview ? <LocalPreview site={preview} /> : <div className="rounded-lg border border-[#b2bf9e] bg-[#f2f6ea] p-3">
                        <h3 className="font-bold text-emerald-900">現在地のマスを調べましょう</h3>
                        <p className="mt-1">基本の1個に熟練度と村独自の抽選を加えて最大4個。場所を移動しても、収穫は3時間に1回です。</p>
                        {/* 測位値と、熟練度のために残るマス単位の記録を区別して伝える。 */}
                        <p className="mt-2 text-xs text-stone-700">確認と収穫のときだけ現在地を送信します。緯度・経度は保存せず、収穫したマスに熟練度を記録します。現地収穫だけで訪れたマスは、他の人の手帳には表示されません。</p>
                    </div>}
                    <details className="text-xs text-stone-700">
                        <summary className="cursor-pointer py-1">{preview ? '通常の収穫品の抽選確率' : '通常の収穫品の基本確率'}</summary>
                        {/* 実際の抽選と同じGPS用設定を表示し、村の追加抽選とは混ぜない。 */}
                        {preview && preview.terrain_bonus_percent > 0 &&
                            <p className="mt-1 text-emerald-800">所属村の地形ボーナス　{preview.terrain_name}のレア以上＋{preview.terrain_bonus_percent}% 適用済み</p>}
                        <p className="mt-1">{(Object.keys(rarities) as ItemRarity[])
                            .map(key => rarities[key].label + ' ' + (preview?.drop_rates ?? status.drop_rates)[key] + '%').join('・')}</p>
                    </details>
                </>}
            {error && <p role="alert" className="text-red-800">{error}</p>}
            {busy ? <p role="status" className="py-2 text-center">{busy}</p> : !status
                ? <button type="button" className="world-primary-button" onClick={refresh}>収穫状況を再確認</button>
                : !status.next_available_at && <>
                    {preview && !preview.warehouse_full && <button type="button" className="world-primary-button"
                        onClick={() => void run('harvest', preview.hex_id)}>収穫する</button>}
                    <button type="button" className={preview ? 'min-h-10 w-full rounded border border-amber-800/30 bg-white/50' : 'world-primary-button'}
                        onClick={() => void run('locate')}>{preview ? '現在地を再確認' : '現在地を確認'}</button>
                </>}
            {!preview && status?.last_result && <Receipt data={status.last_result} fresh={fresh} />}
        </div>
    </SocialDialog>;
}
