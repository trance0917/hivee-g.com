import axios from 'axios';
import { VILLAGE_STOCK_CHANGED } from '../../villageStockEvents';
import { useEffect, useId, useState } from 'react';
import { useWorldStore } from '../../stores/useWorldStore';
import { useWorldUIStore } from '../../stores/useWorldUIStore';
import PanelFrame from './PanelFrame';
import VillageHarvestItems, { type HarvestItem } from './VillageHarvestItems';
import VillageStats from './VillageStats';
import HuntingMasteryInfo, { type HuntingMastery } from './HuntingMasteryInfo';
import type { Trip } from '../expeditions/types';
import VillageTransferDialog from './VillageTransferDialog';
import VillageNamingDialog from './VillageNamingDialog';
import { useCharacters, useUser } from '@/stores/useInitialDataStore';
import { readSpiritTreeGrowth, treeAtLevel } from '../../map/spiritTreeGrowth';

type VillageDetails = {
    id: number;
    name: string | null;
    has_name: boolean;
    naming_action: 'name' | 'rename' | null;
    name_version: number;
    residents_count: number;
    stationed_characters_count: number;
    stationed_preview: { id: number; name: string; specialty: 1 | 2 }[];
    level: number;
    can_join: boolean;
    harvest_items: HarvestItem[];
    hunting_mastery: HuntingMastery | null;
};

type Result = { key: string; village: VillageDetails } | { key: string; error: string };

/** 選択した村の情報を取得し、BottomPanel上部の枠に表示する。 */
export default function HexInfoPanel({ expanded, trips }: { expanded: boolean; trips: Trip[] }) {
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
    const home = user?.village_id;
    const detailKey = [user?.id, home, activeHex].join(':');
    const homeNameChangedAt = activeHex === user?.village?.hex_id ? user?.village?.name_changed_at : null;
    const [transferHex, setTransferHex] = useState<string | null>(null);
    const [editing, setEditing] = useState<{hex: string; previousName: string | null; version: number} | null>(null);
    const [namingHint, setNamingHint] = useState<{hex: string; text: string} | null>(null);
    // 同じ村を開いたまま初入村者が見送った場合や、待機期間が明けた場合にも対応する。
    async function openNaming(hex: string) {
        setNamingHint(null);
        try {
            const {data} = await axios.get<VillageDetails>('/api/villages/' + encodeURIComponent(hex), {loadingScope});
            if (useWorldStore.getState().activeHex !== hex) return;
            if (data.naming_action) {
                setEditing({hex, previousName: data.has_name ? data.name : null, version: data.name_version});
            } else {
                setNamingHint({hex, text: data.has_name
                    ? '改名は入村から30日、前回の命名・改名から30日経過するとできます。'
                    : '最初の村人が命名を選択中です。'});
            }
        } catch {
            setNamingHint({hex, text: '命名の条件を確認できませんでした。もう一度お試しください。'});
        }
    }
    const incoming = characters.filter(character => character.destination_village?.hex_id === activeHex);
    // 到着時は開いている村の駐屯数もサーバーの集計から取り直す。
    const away = new Set(trips.filter(t => t.state !== 'done' && t.state !== 'waiting')
        .flatMap(t => t.members.filter(m => m.mine).map(m => m.id)));
    const ownStationed = characters.filter(character => !away.has(character.id) && !character.destination_village && character.stay_village?.hex_id === activeHex)
        .map(character => character.id).join(',');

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
    }, [isOpen, activeHex, detailKey, loadingScope, ownStationed, stockRevision, homeNameChangedAt]);

    if (!isOpen) return null;
    const current = result?.key === detailKey ? result : null;
    const village = current && 'village' in current ? current.village : null;
    const tree = village?.can_join ? treeAtLevel(readSpiritTreeGrowth(), village.level) : undefined;
    const title = village?.name || '村の情報';

    return (
        <div className={`mb-6 w-96 max-w-full [&_header]:mb-1 [&_header]:pb-1 [&_section>div[aria-busy]]:overflow-y-auto
            ${expanded ? '[&_section>div[aria-busy]]:max-h-[18dvh]' : '[&_section>div[aria-busy]]:max-h-[min(65dvh,calc(100dvh-240px))]'}`}>
            <PanelFrame title={title} titleTooltip={village ? '村ID: ' + village.id : undefined}
                heading={village && <span className="flex items-center gap-2 px-1 pr-7">
                    {/* 精霊樹の透過図版は、成長段階が替わっても同じ正方形に表示する。 */}
                    {tree?.modelStage && <img src={`/assets/images/trees/stage-${tree.modelStage}.webp`}
                        alt={tree.modelName} width={80} height={80} className="size-20 shrink-0 object-contain" />}
                    <span className="break-all">{title}{village.can_join && <span className="block text-xs text-green-800">Lv. {village.level}</span>}</span>
                </span>}
                headerAction={village && village.id === home && activeHex ? <button type="button"
                    className="relative mr-2 mb-1 self-end rounded border border-amber-800/35 bg-amber-50/80 px-2 py-0.5 text-xs text-amber-950 hover:bg-amber-100"
                    onClick={() => void openNaming(activeHex)}>
                    {village.has_name ? '村名を変更' : '村名を決める'}
                </button> : village?.can_join && home && home !== village.id ? <button type="button"
                    className="relative mr-2 mb-1 self-end rounded border border-amber-800/35 bg-amber-50/80 px-2 py-0.5 text-xs text-amber-950 hover:bg-amber-100"
                    onClick={() => setTransferHex(activeHex)}>この村に移籍</button> : undefined}
                loadingScope={loadingScope} compactSpinner onClose={() => closeWindow('hexInfo')}>
                {village && activeHex ? (
                    <div className="px-2 pb-2">
                        {village.id === home && namingHint?.hex === activeHex && <p role="status" className="mb-2 text-sm">{namingHint.text}</p>}
                        <VillageStats key={activeHex + ':' + home} hex={activeHex} residents={village.residents_count} stationed={village.stationed_characters_count}
                            ownStationed={ownStationed} preview={village.stationed_preview} />
                        <VillageHarvestItems key={village.id} items={village.harvest_items} />
                        {village.hunting_mastery && <HuntingMasteryInfo key={detailKey} mastery={village.hunting_mastery}/>}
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
            {editing && editing.hex === activeHex && village?.id === home && <VillageNamingDialog hex={editing.hex}
                edit={{...editing, close: () => {setEditing(null); setStockRevision(value => value + 1);}}} />}
        </div>
    );
}
