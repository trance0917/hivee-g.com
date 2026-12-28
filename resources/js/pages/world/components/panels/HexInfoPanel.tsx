import axios from 'axios';
import { VILLAGE_STOCK_CHANGED } from '../../villageStockEvents';
import { useEffect, useId, useState } from 'react';
import { useWorldStore } from '../../stores/useWorldStore';
import { useWorldUIStore } from '../../stores/useWorldUIStore';
import PanelFrame from './PanelFrame';
import PanelGuide from '../guides/PanelGuide';
import VillageHarvestItems, { type HarvestItem } from './VillageHarvestItems';
import VillageStats from './VillageStats';
import type { StationedFairy } from './VillageRoster';
import HuntingMasteryInfo, { type HuntingMastery } from './HuntingMasteryInfo';
import type { Trip } from '../expeditions/types';
import VillageTransferDialog from './VillageTransferDialog';
import { useWorldSocial } from '../social/worldSocial';
import VillageSettingsIcon from '../settings/VillageSettingsIcon';
import { useCharacters, useUser } from '@/stores/useInitialDataStore';
import { readSpiritTreeGrowth, treeAtLevel } from '../../map/spiritTreeGrowth';
import { openVillageInfo } from '../../map/villageMenuLayout';
import TerritoryBonuses, { type TerrainBonus } from './TerritoryBonuses';
import VillageRecruitment, { VillagePolicy, type Recruitment, type VillagePolicyDetails } from './VillageRecruitment';

type VillageDetails = Recruitment & VillagePolicyDetails & {
    id: number;
    name: string | null;
    flag_url: string | null;
    residents_count: number;
    stationed_characters_count: number;
    stationed_preview: StationedFairy[];
    level: number;
    can_join: boolean;
    can_station: boolean;
    can_found: boolean;
    center_hex_id: string | null;
    center_name: string | null;
    mayor_name: string | null;
    mayor_user_id: number | null;
    disbands_at: string | null;
    bonus_terrains: TerrainBonus[];
    harvest_items: HarvestItem[];
    hunting_mastery: HuntingMastery | null;
    travel_bonus?: {terrain_percent: number; reduction_bps: number};
};

type Result = { key: string; village: VillageDetails } | { key: string; error: string };

/** 選択した村の情報を取得し、旧BottomPanel上部の枠に代わる独立した詳細に表示する。 */
export default function HexInfoPanel({ trips, onOpenFairy }: { trips: Trip[]; onOpenFairy: (id: number) => void }) {
    const activeHex = useWorldStore((state) => state.activeHex);
    const isOpen = useWorldUIStore((state) => state.windows.hexInfo);
    const closeWindow = useWorldUIStore((state) => state.closeWindow);
    const loadingScope = useId();
    const [result, setResult] = useState<Result | null>(null);
    const [stockRevision, setStockRevision] = useState(0);
    useEffect(() => {
        if (!isOpen) return;
        const refresh = () => setStockRevision(value => value + 1);
        window.addEventListener(VILLAGE_STOCK_CHANGED, refresh);
        return () => window.removeEventListener(VILLAGE_STOCK_CHANGED, refresh);
    }, [isOpen]);
    const characters = useCharacters();
    const user = useUser();
    const { openProfile } = useWorldSocial();
    const home = user?.village_id;
    const villageSettingsHex = useWorldUIStore(state => state.villageSettingsHex);
    const setVillageSettingsHex = useWorldUIStore(state => state.setVillageSettingsHex);
    const setTreeHex = useWorldUIStore(state => state.setTreeHex);
    const detailKey = [user?.id, home, activeHex].join(':');
    const homeNameChangedAt = activeHex === user?.village?.hex_id ? user?.village?.name_changed_at : null;
    const [transferHex, setTransferHex] = useState<string | null>(null);
    const incoming = characters.filter(character => character.destination_village?.hex_id === activeHex);
    // 到着やレベルアップ時は、開いている村の駐屯数と妖精の紋章も更新する。
    const away = new Set(trips.filter(t => t.state !== 'done' && t.state !== 'waiting')
        .flatMap(t => t.members.filter(m => m.mine).map(m => m.id)));
    const ownStationed = characters.filter(character => !away.has(character.id) && !character.destination_village && character.stay_village?.hex_id === activeHex)
        .map(character => `${character.id}:${character.level}`).join(',');

    useEffect(() => {
        if (!isOpen || !activeHex) return;
        const controller = new AbortController();
        // 連続してセルをクリックしたときは、古い村の応答で上書きしない。
        axios.get<VillageDetails>('/api/villages/' + encodeURIComponent(activeHex), {
            params: { with_harvest_items: true, with_stationed_preview: true, with_hunting_mastery: true }, signal: controller.signal, loadingScope,
        }).then(({ data }) => {
            if (!controller.signal.aborted) setResult({ key: detailKey, village: data });
        }).catch((error) => {
            if (controller.signal.aborted) return;
            const status = axios.isAxiosError(error) ? error.response?.status : undefined;
            const message = status === 404 ? 'このマスに村は登録されていません。'
                : status === 401 ? '村の情報を見るにはログインしてください。'
                    : '村の情報を取得できませんでした。';
            setResult({ key: detailKey, error: message });
        });
        return () => controller.abort();
    }, [isOpen, activeHex, detailKey, loadingScope, ownStationed, stockRevision, homeNameChangedAt, villageSettingsHex]);

    if (!isOpen) return null;
    // 駐屯名簿には他の村民の妖精もいる。右下の顔と同じ所有IDにだけ操作を割り当てる。
    const fairyActions = new Map<number, () => void>(characters.map(c => [c.id, () => onOpenFairy(c.id)]));
    const current = result?.key === detailKey ? result : null;
    const village = current && 'village' in current ? current.village : null;
    const title = village?.name || '村の情報';
    const centerHex = village?.center_hex_id;
    const mayorId = village?.mayor_user_id;
    const isHome = village && village.id === home && activeHex === user?.village?.hex_id;
    // 奉納直後は地図の取得時より新しい所属村のレベルで図版と段階をそろえる。
    const tree = village?.can_join ? treeAtLevel(readSpiritTreeGrowth(), isHome ? user.village.level : village.level) : undefined;

    return (
        // チャットの開閉で表示位置や読みかけのスクロール位置を変えない。
        <div className="world-village-sheet" role="region" aria-label="選択した村の情報">
            <PanelFrame title={title} titleTooltip={village ? '村ID: ' + village.id : undefined}
                heading={village && <span className="flex items-center gap-2 pl-1">
                    {/* 精霊樹の透過図版は、成長段階が替わっても同じ正方形に表示する。 */}
                    {tree && <button type="button" aria-label={title+'の精霊樹の詳細'} title="精霊樹の詳細"
                        className="grid w-16 shrink-0 justify-items-center rounded-sm text-xs text-emerald-900 hover:bg-amber-100/60 disabled:cursor-default"
                        disabled={!user || user.profile_setup_required} onClick={() => setTreeHex(activeHex)}>
                        {tree.modelStage && <img src={`/assets/images/trees/stage-${tree.modelStage}.webp`}
                            alt={tree.name} width={64} height={64} className="size-16 object-contain" />}
                        {user && !user.profile_setup_required && <span className="underline underline-offset-2">精霊樹 ›</span>}
                    </button>}
                    {village.flag_url && <img src={village.flag_url} alt="村旗" width={32} height={32} className="size-8 shrink-0 rounded border border-amber-800/20 object-contain"/>}
                    <span className="break-all">{title}{village.can_join &&
                        <span className="block text-xs text-green-800">Lv. {isHome ? user.village.level : village.level}</span>}</span>
                </span>}
                headerAction={<>
                    {/* 村の設定・閉じるボタンの下で、選んだ場所に応じた解説を開く。 */}
                    {village && <div className="grid w-14 shrink-0 justify-items-end pt-7">
                        {isHome ? <PanelGuide topic="offering" related={['village', 'terrain', 'mastery']}/>
                            : <PanelGuide topic="mastery" related={['travel', 'village', 'terrain']}/>}
                    </div>}
                    {isHome && <button type="button" aria-label="村の設定" title="村の設定"
                        className="absolute top-[8px] right-[34px] grid size-[26px] place-items-center rounded text-slate-500 hover:bg-slate-100 hover:text-slate-900"
                        onClick={() => setVillageSettingsHex(activeHex)}>
                        <VillageSettingsIcon className="size-4"/>
                    </button>}
                    {/* 既存村の中心か、7マスを確保できる空き地だけを移籍先にする。 */}
                    {village && (village.can_join || village.can_found) && !!home && home !== village.id && <button type="button"
                        className="relative mr-8 min-h-7 shrink-0 self-end rounded border border-amber-800/35 bg-amber-50/80 px-2 py-0.5 text-xs text-amber-950 hover:bg-amber-100"
                        onClick={() => setTransferHex(activeHex)}>{village.can_found ? 'ここに開村して移籍' : 'この村に移籍'}</button>}
                </>}
                loadingScope={loadingScope} compactSpinner onClose={() => closeWindow('hexInfo')}>
                {village && activeHex ? (
                    <div className="px-2 pb-2">
                        {/* 周辺の狩場からも現在の村長を確認し、村の中心へ直接移れる。 */}
                        {centerHex && <div className="mb-2 flex flex-wrap items-baseline gap-x-4 gap-y-1 text-sm text-stone-700">
                            {centerHex !== activeHex &&
                                <button type="button" className="break-all text-emerald-900 underline underline-offset-4"
                                    onClick={() => openVillageInfo(centerHex)}>
                                    {village.center_name ?? '村'}の中心を見る ›
                                </button>}
                            <span className="break-all"><span className="mr-2 text-stone-500">村長</span>
                                {mayorId && home
                                    ? <button type="button" aria-label={village.mayor_name + 'の村民手帳を開く'}
                                        onClick={() => openProfile(mayorId)}
                                        className="min-h-7 break-all text-emerald-900 underline underline-offset-4 hover:text-emerald-700">
                                        {village.mayor_name}
                                    </button>
                                    : village.mayor_name ?? '不在'}
                            </span>
                            {/* 周辺から見たときも、駐屯だけでは廃村を防げないことを知らせる。 */}
                            {village.disbands_at && <span className="text-amber-900">
                                {new Date(village.disbands_at).toLocaleString('ja-JP', {timeZone: 'Asia/Tokyo'})}（日本時間）廃村予定。入村で取り消されます。
                            </span>}
                        </div>}
                        {/* その村の村民だけに届く方針は、公開の募集文と別枠にする。 */}
                        {centerHex && centerHex === user?.village?.hex_id && <VillagePolicy village={village} />}
                        {/* 周囲のマスでも所属する村の募集文を確認できる。 */}
                        <VillageRecruitment village={village} />
                        {/* 精霊樹の経験値は所属村だけに表示し、妖精と同じく同期した値を使う。 */}
                        {isHome && typeof user.village.exp_progress_percent === 'number' &&
                            <label className="world-tree-progress">精霊樹 EXP
                                <progress value={user.village.exp_progress_percent} max={100} />
                                <span>{user.village.exp_progress_percent.toFixed(2)}%</span>
                            </label>}
                        {/* 村人は中心だけ。周囲や空き地の駐屯数は選んだマスのものを表示する。 */}
                        {(village.can_join || village.can_station) && <VillageStats key={activeHex + ':' + home + ':' + village.can_join} hex={activeHex}
                            residents={village.can_join ? village.residents_count : null} stationed={village.stationed_characters_count}
                            ownStationed={ownStationed} preview={village.stationed_preview} fairyActions={fairyActions} />}
                        <VillageHarvestItems key={village.id} items={village.harvest_items} />
                        {village.hunting_mastery && <HuntingMasteryInfo key={detailKey} mastery={village.hunting_mastery}/>}
                        {/* 妖精の速度とは分けて、選択中のマスに入るときの短縮率だけを示す。 */}
                        {village.travel_bonus && <div className="flex flex-wrap items-baseline justify-between gap-x-3 px-1 py-1 text-sm">
                            <span className="font-semibold">このマスの移動時間</span>
                            <span className="tabular-nums">
                                <span className="mr-3 text-xs text-stone-600">地形分 {village.travel_bonus.terrain_percent}%</span>
                                <strong>{village.travel_bonus.reduction_bps / 100}%短縮{village.travel_bonus.reduction_bps === 8000 && '（上限）'}</strong>
                            </span>
                        </div>}
                        {/* 周囲マスの応答にも村全体の内訳が含まれる。各マスでは上の移動短縮率だけを示す。 */}
                        {centerHex === activeHex && village.bonus_terrains?.length > 0 &&
                            <TerritoryBonuses key={detailKey} bonuses={village.bonus_terrains} />}
                    </div>
                ) : (
                    <p className="px-2 py-1 text-sm text-slate-500" role="status">
                        {current && 'error' in current ? current.error : activeHex ? '村の情報を読み込み中…' : 'マップ上のマスを選んでください。'}
                    </p>
                )}
                {incoming.length > 0 && <ul aria-label="この村に向かう妖精" className="mt-2 space-y-1 border-t border-purple-200 px-2 pt-2 text-sm text-purple-900">
                    {incoming.map(character => <li key={character.id}>{character.name}が移動中</li>)}
                </ul>}
            </PanelFrame>
            {village && activeHex && activeHex === transferHex && <VillageTransferDialog key={activeHex} hex={activeHex}
                name={title} onClose={() => setTransferHex(null)} />}
        </div>
    );
}
