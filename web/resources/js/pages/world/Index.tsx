import { useCallback, useEffect, useState, type MouseEvent } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { useSceneBgm } from '@/audio/useSceneBgm';
import CharacterCreationModal from '@/pages/world/components/panels/CharacterCreationModal';
import { useCharacters, usePendingCharacter, useUser } from '@/stores/useInitialDataStore';
import VillageSelectionPanel, { type VillagePick } from './components/panels/VillageSelectionPanel';
import VillageNamingDialog from './components/panels/VillageNamingDialog';
import SocialDialog from './components/social/SocialDialog';
import {useWorldUIStore} from './stores/useWorldUIStore';
import WorldMap from '@/pages/world/components/WorldMap';
import ExpeditionModal from './components/expeditions/ExpeditionModal';
import {useExpeditions} from './components/expeditions/useExpeditions';
import {isMyActiveTrip, type ExpeditionScreen} from './components/expeditions/types';
import MapActionMenu from './components/MapActionMenu';
import BossBoard from './components/bosses/BossBoard';
import ActiveBosses from './components/bosses/ActiveBosses';
import {useBossBoard} from './components/bosses/state';
import CharacterTravelModal from './components/panels/CharacterTravelModal';
import { openVillageInfo, type MapMenuAnchor } from './map/villageMenuLayout';

import WorldSocialProvider from './components/social/WorldSocialProvider';
import VillageSettings from './components/settings/VillageSettings';
import SpiritTreeDialog from './components/tree/SpiritTreeDialog';
import WorldSettings from './components/settings/WorldSettings';
import TopPanel from '@/pages/world/components/panels/TopPanel';
import InventoryModal from './components/inventory/InventoryModal';
import { useWarehouseWarning } from './components/inventory/useWarehouseWarning';
import LoginBonus from './components/LoginBonus';
import HarvestCollection from './components/HarvestCollection';
import GpsHarvest, { GpsHarvestButton } from './components/GpsHarvest';
import { VILLAGE_STOCK_CHANGED } from './villageStockEvents';
import FairyDetailsModal from './components/inventory/FairyDetailsModal';
import ShopModal from './components/shop/ShopModal';


import {DESTINATION_GUIDE, destinationPrompt, useFairyDestinations, type DestinationMode} from './hooks/useFairyDestinations';
import BottomPanel from '@/pages/world/components/panels/BottomPanel';
import { WorldMapProvider } from '@/pages/world/context/WorldMapContext';
import {MAP_STYLE_URL} from "@/pages/world/map/config";

/** 画面構成のみ。マップとUIの実装詳細をここに増やさない。 */
export default function Index() {
    useSceneBgm('bgm-2');
    const navigate = useNavigate();
    const user = useUser();
    const nameNotice = useWorldUIStore(state => state.villageNameNotice);
    const clearNameNotice = () => useWorldUIStore.getState().setVillageNameNotice(null);
    useEffect(() => () => useWorldUIStore.getState().setVillageNameNotice(null), [user?.id]);
    const [params, setParams] = useSearchParams();
    const villageSettingsHex = useWorldUIStore(state => state.villageSettingsHex);
    const setVillageSettingsHex = useWorldUIStore(state => state.setVillageSettingsHex);
    const treeHex = useWorldUIStore(state => state.treeHex);
    const setTreeHex = useWorldUIStore(state => state.setTreeHex);
    // アカウント・所属の変更時には個別の履歴と奉納中の選択を破棄する。
    useEffect(() => { setTreeHex(null); }, [user?.id, user?.village_id, setTreeHex]);
    useEffect(() => { setVillageSettingsHex(null); }, [user?.id, user?.village_id, setVillageSettingsHex]);
    const pendingFairy = usePendingCharacter();
    const characters = useCharacters();
    const shopOpen = !!user && !!user.village_id && characters.length > 0 && !pendingFairy && (params.get('shop') === '1' || params.has('shop_order'));
    const [inventoryOpen, setInventoryOpen] = useState(false);
    const [collectionOpen, setCollectionOpen] = useState(false);
    const [bossListOpen, setBossListOpen] = useState(false);
    const [bonusOpen, setBonusOpen] = useState(false);
    const [bonusDate, setBonusDate] = useState('');
    // 端末の現在地と直近の収穫結果は利用中のアカウントの画面でのみ扱う。
    const [gpsOwner, setGpsOwner] = useState<number | null>(null);
    const [gpsReceipt, setGpsReceipt] = useState('');
    // 入村・開村の確定後にだけ現地収穫を案内する。妖精の所持や遠征状況は問わない。
    const canUseGpsHarvest = !!user?.village_id && !user.profile_setup_required;
    const gpsOpen = canUseGpsHarvest && gpsOwner === user.id;
    useEffect(() => { setGpsOwner(null); setGpsReceipt(''); }, [user?.id, canUseGpsHarvest]);
    // 確定応答が途切れて前回結果から復旧した場合も、地図・村詳細・図鑑を一度だけ再取得する。
    useEffect(() => {
        if (gpsReceipt) window.dispatchEvent(new Event(VILLAGE_STOCK_CHANGED));
    }, [gpsReceipt]);
    const [fairiesOpen, setFairiesOpen] = useState(false);
    const [settingsOpen, setSettingsOpen] = useState(false);
    const canOpenInventory = !!user?.village_id && characters.length > 0 && !pendingFairy;
    function toggleShop(open: boolean) {
        setParams(old => {
            const next = new URLSearchParams(old);
            if (open) next.set('shop', '1');
            else { next.delete('shop'); next.delete('shop_order'); }
            return next;
        }, { replace: true });
    }
    const needsVillage = user != null && user.village_id == null;
    // 入村候補はこの画面だけの一時状態。正式な所属はAPIの成功時に反映する。
    // 説明を終えた本人だけが選べる。確認を閉じても、青と緑を同時に探せる地図に留まる。
    const [villagePicker, setVillagePicker] = useState<{ owner: number; pick: VillagePick | null } | null>(null);
    const choosingVillage = needsVillage && villagePicker?.owner === user.id;
    const candidate = choosingVillage ? villagePicker?.pick ?? null : null;
    const selectVillage = (hex: string, kind: VillagePick['kind']) => setVillagePicker({ owner: user.id, pick: {hex, kind} });
    const [menuAnchor, setMenuAnchor] = useState<MapMenuAnchor | null>(null);
    // 村の選択と妖精の操作カードを同期し、再入場時は直前のアカウントの選択を持ち越さない。
    const fairyPanel = useWorldUIStore(state => state.fairyPanel);
    const setFairyPanel = useWorldUIStore(state => state.setFairyPanel);
    useEffect(() => () => {
        const ui = useWorldUIStore.getState();
        ui.setFairyPanel(null);
        ui.closeWindow('hexInfo');
    }, [user?.id]);
    const menuFairy = menuAnchor?.kind === 'fairy' ? characters.find(c => c.id === menuAnchor.fairyId) : null;
    const [travel, setTravel] = useState<{hex: string; fairy?: number; returnHome?: boolean} | null>(null);
    const picker = useFairyDestinations();
    // 駐屯地選びから採集に切り替える場合も、同じ妖精の重量制限を適用する。
    const harvestBlocked = picker.selection?.mode === 'station' && characters.some(c => c.id === picker.selection?.fairy && c.bag_full);
    const [mapFairy, setMapFairy] = useState<number | null>(null);
    const [expedition, openExpedition] = useState<ExpeditionScreen|null>(null);
    const expeditions = useExpeditions(canOpenInventory ? user?.id : undefined);
    // マップ上の発見と手帳の履歴は同じ出現詳細を開く。
    const boss=useBossBoard(s=>s.selected);
    const warehouse = useWarehouseWarning({
        userId: canOpenInventory ? user.id : undefined, bonusDate, gpsReceipt, inventoryOpen, shopOpen, trips: expeditions.trips,
    });
    const travelOpen = travel !== null;
    const villageDialogOpen = !!villageSettingsHex || !!treeHex;
    const pickingBlocked = villageDialogOpen || !!expedition || travelOpen || shopOpen || inventoryOpen || fairiesOpen || settingsOpen || collectionOpen || bossListOpen || bonusOpen || gpsOpen || !canOpenInventory;
    const {setSelection} = picker;
    const clearFairySelection = useCallback(() => {
        setSelection(null);
        setFairyPanel(null);
        setMapFairy(null);
        setMenuAnchor(null);
    }, [setSelection, setFairyPanel]);
    useEffect(() => { if (pickingBlocked) setSelection(null); }, [pickingBlocked, setSelection]);
    useEffect(() => {
        if (!picker.selection) return;
        const escape = (e: KeyboardEvent) => { if (e.key === 'Escape') setSelection(null); };
        window.addEventListener('keydown', escape);
        return () => window.removeEventListener('keydown', escape);
    }, [picker.selection, setSelection]);
    function pickForFairy(fairy: number, mode: DestinationMode) {
        setFairyPanel(null);
        setMapFairy(null);
        setMenuAnchor(null);
        useWorldUIStore.getState().closeWindow('hexInfo');
        setSelection({fairy, mode});
        window.dispatchEvent(new CustomEvent(DESTINATION_GUIDE, {detail: destinationPrompt[mode]}));
    }
    function chooseDestination(hex: string) {
        if (!picker.selection || !picker.hexes?.has(hex)) return;
        const {fairy, mode} = picker.selection;
        setSelection(null);
        if (mode === 'harvest') openExpedition({kind: 'form', hex, fairy});
        else setTravel({hex, fairy});
    }
    function returnHome(fairy: number) {
        if (!user?.village?.hex_id) return;
        clearFairySelection();
        setFairiesOpen(false);
        setTravel({hex: user.village.hex_id, fairy, returnHome: true});
    }
    const closeMenu = useCallback(() => setMenuAnchor(null), []);
    useEffect(() => {
        if (menuAnchor?.kind !== 'fairy') return;
        const onExpedition = expeditions.trips.some(t => t.state !== 'done' &&
            t.members.some(m => m.mine && m.id === menuAnchor.fairyId && !m.settled_at));
        if (pickingBlocked || !menuFairy?.stay_village || menuFairy.destination_village || onExpedition) closeMenu();
    }, [menuAnchor, menuFairy, expeditions.trips, pickingBlocked, closeMenu]);
    function runMapAction(mode: DestinationMode) {
        if (!menuAnchor) return;
        if (menuAnchor.kind === 'fairy') pickForFairy(menuAnchor.fairyId, mode);
        else if (mode === 'harvest') openExpedition({kind: 'form', hex: menuAnchor.hex});
        else setTravel({hex: menuAnchor.hex});
    }

    const [isLeaveToWorld, setIsLeaveToWorld] = useState(false);
    const [isEnterToWorld, setIsEnterToWorld] = useState(false);
    useEffect(() => {
        setIsEnterToWorld(true);
    }, []);
    const onLeaveClick = (path: string) => (e: MouseEvent<HTMLAnchorElement>) => {
        e.preventDefault();

        if (isLeaveToWorld) return;

        setIsLeaveToWorld(true);

        setTimeout(() => {
            navigate(path);
        }, 700);
    };

    return (
        <WorldMapProvider onVisitVillage={clearFairySelection}>
            {/* アカウント切替時は配下のパネルもまとめて初期化する。下部パネルに同じIDのキーは不要。 */}
            <WorldSocialProvider key={`world-social-${user?.id ?? 'guest'}`} userId={user?.village_id ? user.id : undefined}
                onEditProfile={() => setSettingsOpen(true)}
                onResult={id => openExpedition({kind: 'board', tab: 'results', resultId: id})}>
            <div className="world-screen relative h-dvh w-screen overflow-hidden">
                {/* 同じ階層の画面は種類とIDで区別する。持ち物とログインボーナスのように同じIDでも、閉じた画面を確実に取り除く。 */}
                {canOpenInventory && boss && <BossBoard key={`boss-${boss.id}`} target={boss} refresh={expeditions.refresh}/>}
                {canOpenInventory && bossListOpen && <ActiveBosses close={() => setBossListOpen(false)} />}
                <WorldMap destinationMode={picker.selection?.mode} destinations={picker.hexes} onDestination={chooseDestination} mapFairy={mapFairy} onMapFairy={setMapFairy} trips={expeditions.trips} clockOffset={expeditions.offset} onRecruit={target=>openExpedition({kind:'board',target})}
                    cellSelectionLocked={(needsVillage && (!choosingVillage || !!candidate)) || villageDialogOpen || !!expedition || travelOpen || shopOpen || inventoryOpen || fairiesOpen || gpsOpen}
                    onVillagePick={needsVillage ? selectVillage : undefined} villageCandidate={candidate?.hex} onMenu={setMenuAnchor} />
                {picker.selection && <div className="absolute top-[calc(max(12px,env(safe-area-inset-top))+3.75rem)] left-1/2 z-20 flex w-max max-w-[96vw] -translate-x-1/2 flex-wrap items-center gap-x-3 gap-y-1 rounded border border-amber-300 bg-amber-50/95 px-3 py-2 text-sm shadow">
                    <span role="status">{picker.message}</span>
                    <button type="button" disabled={harvestBlocked} title={harvestBlocked ? 'バッグがいっぱいです' : undefined}
                        className="underline disabled:cursor-not-allowed disabled:text-stone-400" onClick={() => {
                        if (picker.selection) pickForFairy(picker.selection.fairy, picker.selection.mode === 'harvest' ? 'station' : 'harvest');
                    }}>{picker.selection.mode === 'harvest' ? '駐屯地選びに切替' : '採集先選びに切替'}</button>
                    <button type="button" aria-label="行き先の選択をキャンセル" title="行き先の選択をキャンセル"
                        className="grid size-7 shrink-0 place-items-center rounded text-xl leading-none hover:bg-amber-100" onClick={()=>setSelection(null)}>×</button>
                </div>}
                {!picker.selection && !needsVillage && menuAnchor && (
                    <MapActionMenu key={menuAnchor.kind === 'fairy' ? `fairy-menu-${menuAnchor.fairyId}` : `village-menu-${menuAnchor.hex}`} anchor={menuAnchor} onClose={closeMenu}
                        onSettings={menuAnchor.kind === 'village' && menuAnchor.hex === user?.village?.hex_id ? () => setVillageSettingsHex(menuAnchor.hex) : undefined}
                        hasBagItems={!!menuFairy?.has_bag_items} bagFull={!!menuFairy?.bag_full} onBag={fairyId => setFairyPanel({kind: 'bag', fairyId})}
                        onReturnHome={user?.village?.hex_id && menuFairy?.stay_village && menuFairy.stay_village.hex_id !== user.village.hex_id ? returnHome : undefined}
                        onHarvest={() => runMapAction('harvest')} onMove={() => runMapAction('station')} />
                )}
                {travel && <CharacterTravelModal key={`travel-${travel.hex}`} hex={travel.hex} initialFairy={travel.fairy} returnHome={travel.returnHome}
                    onClose={() => setTravel(null)} onReselectDestination={fairy => {
                        setTravel(null);
                        pickForFairy(fairy, 'station');
                    }} />}
                {/* /worldでは初回入村を優先し、続いて最初の妖精または購入済みの枠を設定する。
                    初回のみ系統と名前を先に仮選択し、入村・開村後に正式作成する。 */}
                {nameNotice && nameNotice.owner === user?.id ? (
                    <SocialDialog title="村名のお知らせ" close={clearNameNotice}>
                        <p>{nameNotice.message}</p>
                        <div className="mt-4 text-right"><button type="button" className="world-primary-button" onClick={clearNameNotice}>確認しました</button></div>
                    </SocialDialog>
                ) : needsVillage ? (
                    <VillageSelectionPanel key={user.id} owner={user.id} needsFairy={!characters.length && !pendingFairy}
                        picking={choosingVillage} candidate={candidate} showMap={() => setVillagePicker({owner: user.id, pick: null})} showGuide={() => setVillagePicker(null)} />
                ) : user?.village_naming_pending && !user.village_journey && user.village?.hex_id ? (
                    <VillageNamingDialog key={`naming-${user.village.hex_id}`} hex={user.village.hex_id} />
                ) : (
                    <CharacterCreationModal />
                )}
                {/* 上下とも透明な部分では地図に直接触れられる。メニューを開いてもマップの幅・高さは変えない。 */}
                {/* 測位中は地図を広く見せる。チャットの入力途中の内容は保持する。 */}
                <div inert={travelOpen || gpsOpen} style={{ visibility: gpsOpen ? 'hidden' : undefined }} className="world-hud pointer-events-none absolute inset-0 z-10">
                    <div className={`world-hud-top pointer-events-none absolute z-10 flex items-center transition-[opacity,translate] duration-500 motion-reduce:transition-none ${
                        isEnterToWorld && !isLeaveToWorld ? 'translate-y-0 opacity-100' : '-translate-y-full opacity-0'
                    }`}>
                        <TopPanel onLeaveClick={onLeaveClick} profileId={canOpenInventory ? user?.id : undefined} unreadCount={expeditions.unreadCount} onJournalClick={canOpenInventory ? () => openExpedition({kind:'board'}) : undefined}
                            hasActiveTrips={expeditions.trips.some(isMyActiveTrip)}
                            warehouseOverCapacity={warehouse.overCapacity}
                            onHomeVillageClick={canOpenInventory && user.village?.hex_id ? () => {
                                clearFairySelection();
                                openVillageInfo(user.village.hex_id);
                            } : undefined}
                            onSettingsClick={canOpenInventory ? () => setSettingsOpen(true) : undefined}
                            onCollectionClick={canOpenInventory ? () => setCollectionOpen(true) : undefined}
                            onBossListClick={canOpenInventory ? () => {
                                // 出現場所へ移動したらそのままボスを選べるよう、行き先選択と村の詳細を閉じる。
                                clearFairySelection();
                                useWorldUIStore.getState().closeWindow('hexInfo');
                                setBossListOpen(true);
                            } : undefined}
                            onFairiesClick={canOpenInventory ? () => setFairiesOpen(true) : undefined}
                            onInventoryClick={canOpenInventory ? () => setInventoryOpen(true) : undefined}
                            onShopClick={canOpenInventory ? () => toggleShop(true) : undefined} />
                    </div>

                    {/* 現地収穫は妖精を選ばずに開く。スマホでも最初に見える位置に置く。 */}
                    {canUseGpsHarvest && <GpsHarvestButton onClick={() => {
                        clearFairySelection();
                        useWorldUIStore.getState().closeWindow('hexInfo');
                        setGpsOwner(user.id);
                    }} />}
                    {/* 入村中は地図を広く使い、通常のマス情報は入村後に表示する。 */}
                    {!needsVillage && <BottomPanel fairyPanel={fairyPanel} onFairyPanel={setFairyPanel}
                        onPick={pickForFairy} onReturnHome={returnHome} cancelPick={()=>setSelection(null)}
                        onTrip={id=>openExpedition({kind:'trip',id})} trips={expeditions.trips} clockOffset={expeditions.offset}
                        onShowFairy={id => {clearFairySelection(); setMapFairy(id);}} onShop={()=>toggleShop(true)}/>}
                </div>
                {canOpenInventory && inventoryOpen && <InventoryModal key={`inventory-${user.id}`} userId={user.id} stockRevision={warehouse.revision} onUsage={warehouse.updateUsage}
                    onLoginBonus={() => setBonusOpen(true)} onClose={() => setInventoryOpen(false)} />}
                {canOpenInventory && collectionOpen && <HarvestCollection close={() => setCollectionOpen(false)}/>}
                {/* 同じユーザーのログイン報酬とキーを分け、画面を閉じた時にダイアログを確実に破棄する。 */}
                {gpsOpen && <GpsHarvest key={'gps-' + user.id} owner={user.id} onReceipt={setGpsReceipt} close={() => setGpsOwner(null)} />}
                {villageSettingsHex && villageSettingsHex === user?.village?.hex_id && <VillageSettings key={`village-settings-${villageSettingsHex}`} hex={villageSettingsHex} close={() => setVillageSettingsHex(null)}/>}
                {treeHex && user && !user.profile_setup_required && <SpiritTreeDialog key={`tree-${treeHex}-${user.id}-${user.village_id}`}
                    hex={treeHex} owner={user.id} onUsage={warehouse.updateUsage} close={() => setTreeHex(null)} />}
                {canOpenInventory && settingsOpen && <WorldSettings close={() => setSettingsOpen(false)}/>}
                {canOpenInventory && fairiesOpen && <FairyDetailsModal fairies={characters} trips={expeditions.trips} clockOffset={expeditions.offset}
                    onReturnHome={returnHome} onClose={() => setFairiesOpen(false)} onShop={() => { setFairiesOpen(false); toggleShop(true); }} />}
                {expedition && canOpenInventory && <ExpeditionModal onBag={fairyId => {openExpedition(null); clearFairySelection(); setFairyPanel({kind:'bag', fairyId});}}
                    onShowFairy={id=>{openExpedition(null);setMenuAnchor(null);setMapFairy(id);}} screen={expedition} open={openExpedition} close={()=>openExpedition(null)} {...expeditions}/>}
                {shopOpen && <ShopModal userId={user.id} onClose={() => toggleShop(false)}/>}
                {/* アカウントを切り替えたときは選択中の報酬と受取状態も初期化する。 */}
                {user && !user.profile_setup_required && <LoginBonus key={`login-bonus-${user.id}`} owner={user.id} open={bonusOpen}
                    canAnnounce={canOpenInventory && !user.village_naming_pending && !nameNotice && !shopOpen && !inventoryOpen && !collectionOpen && !bossListOpen && !settingsOpen && !villageDialogOpen && !fairiesOpen && !expedition && !travelOpen && !gpsOpen}
                    onClose={() => setBonusOpen(false)} onReceipt={setBonusDate}/>}
            </div>
            </WorldSocialProvider>
        </WorldMapProvider>
    );
}
