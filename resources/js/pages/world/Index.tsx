import { useCallback, useEffect, useState, type MouseEvent } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { useSceneBgm } from '@/audio/useSceneBgm';
import CharacterCreationModal from '@/pages/world/components/panels/CharacterCreationModal';
import { useCharacters, usePendingCharacter, useUser } from '@/stores/useInitialDataStore';
import VillageSelectionPanel from './components/panels/VillageSelectionPanel';
import VillageNamingDialog from './components/panels/VillageNamingDialog';
import SocialDialog from './components/social/SocialDialog';
import {useWorldUIStore} from './stores/useWorldUIStore';
import WorldMap from '@/pages/world/components/WorldMap';
import WorldMapGuide from './components/guides/WorldMapGuide';
import ExpeditionModal from './components/expeditions/ExpeditionModal';
import {useExpeditions} from './components/expeditions/useExpeditions';
import {isMyActiveTrip, type ExpeditionScreen} from './components/expeditions/types';
import MapActionMenu from './components/MapActionMenu';
import CharacterTravelModal from './components/panels/CharacterTravelModal';
import { openVillageInfo, type MapMenuAnchor } from './map/villageMenuLayout';

import WorldSocialProvider from './components/social/WorldSocialProvider';
import VillageSettings from './components/settings/VillageSettings';
import WorldSettings from './components/settings/WorldSettings';
import TopPanel from '@/pages/world/components/panels/TopPanel';
import InventoryModal from './components/inventory/InventoryModal';
import { useWarehouseWarning } from './components/inventory/useWarehouseWarning';
import LoginBonus from './components/LoginBonus';
import HarvestCollection from './components/HarvestCollection';
import FairyDetailsModal from './components/inventory/FairyDetailsModal';
import ShopModal from './components/shop/ShopModal';


import {DESTINATION_GUIDE, destinationPrompt, useFairyDestinations, type DestinationMode} from './hooks/useFairyDestinations';
import BottomPanel, { type FairyPanel } from '@/pages/world/components/panels/BottomPanel';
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
    useEffect(() => { setVillageSettingsHex(null); }, [user?.id, user?.village_id, setVillageSettingsHex]);
    const pendingFairy = usePendingCharacter();
    const characters = useCharacters();
    const shopOpen = !!user && !!user.village_id && characters.length > 0 && !pendingFairy && (params.get('shop') === '1' || params.has('shop_order'));
    const [inventoryOpen, setInventoryOpen] = useState(false);
    const [collectionOpen, setCollectionOpen] = useState(false);
    const [bonusOpen, setBonusOpen] = useState(false);
    const [bonusDate, setBonusDate] = useState('');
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
    const [candidateHex, setCandidateHex] = useState<string | null>(null);
    const [menuAnchor, setMenuAnchor] = useState<MapMenuAnchor | null>(null);
    const [fairyPanel, setFairyPanel] = useState<FairyPanel>(null);
    const menuFairy = menuAnchor?.kind === 'fairy' ? characters.find(c => c.id === menuAnchor.fairyId) : null;
    const [travel, setTravel] = useState<{hex: string; fairy?: number; returnHome?: boolean} | null>(null);
    const picker = useFairyDestinations();
    // 駐屯地選びから採集に切り替える場合も、同じ妖精の重量制限を適用する。
    const harvestBlocked = picker.selection?.mode === 'station' && characters.some(c => c.id === picker.selection?.fairy && c.bag_full);
    const [mapFairy, setMapFairy] = useState<number | null>(null);
    const [expedition, openExpedition] = useState<ExpeditionScreen|null>(null);
    const expeditions = useExpeditions(canOpenInventory ? user?.id : undefined);
    const warehouse = useWarehouseWarning({
        userId: canOpenInventory ? user.id : undefined, bonusDate, inventoryOpen, shopOpen, trips: expeditions.trips,
    });
    const travelOpen = travel !== null;
    const pickingBlocked = !!villageSettingsHex || !!expedition || travelOpen || shopOpen || inventoryOpen || fairiesOpen || settingsOpen || collectionOpen || bonusOpen || !canOpenInventory;
    const {setSelection} = picker;
    const clearFairySelection = useCallback(() => {
        setSelection(null);
        setFairyPanel(null);
        setMapFairy(null);
        setMenuAnchor(null);
    }, [setSelection]);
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
    });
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
            <WorldSocialProvider key={user?.id ?? 'guest'} userId={user?.village_id ? user.id : undefined}
                onEditProfile={() => setSettingsOpen(true)}
                onResult={id => openExpedition({kind: 'board', tab: 'results', resultId: id})}>
            <div className="world-screen relative h-screen w-screen overflow-hidden">
                <WorldMap destinationMode={picker.selection?.mode} destinations={picker.hexes} onDestination={chooseDestination} mapFairy={mapFairy} onMapFairy={setMapFairy} trips={expeditions.trips} clockOffset={expeditions.offset} onRecruit={target=>openExpedition({kind:'board',target})} cellSelectionLocked={!!villageSettingsHex || !!expedition || travelOpen || shopOpen || inventoryOpen || fairiesOpen} onVillagePick={needsVillage ? setCandidateHex : undefined} onMenu={setMenuAnchor} />
                {picker.selection && <div className="absolute top-16 left-1/2 z-20 flex w-max max-w-[96vw] -translate-x-1/2 flex-wrap items-center gap-x-3 gap-y-1 rounded border border-amber-300 bg-amber-50/95 px-3 py-2 text-sm shadow">
                    <span role="status">{picker.message}</span>
                    <button type="button" disabled={harvestBlocked} title={harvestBlocked ? 'バッグがいっぱいです' : undefined}
                        className="underline disabled:cursor-not-allowed disabled:text-stone-400" onClick={() => {
                        if (picker.selection) pickForFairy(picker.selection.fairy, picker.selection.mode === 'harvest' ? 'station' : 'harvest');
                    }}>{picker.selection.mode === 'harvest' ? '駐屯地選びに切替' : '採集先選びに切替'}</button>
                    <button type="button" aria-label="行き先の選択をキャンセル" title="行き先の選択をキャンセル"
                        className="grid size-7 shrink-0 place-items-center rounded text-xl leading-none hover:bg-amber-100" onClick={()=>setSelection(null)}>×</button>
                </div>}
                {!picker.selection && !needsVillage && menuAnchor && (
                    <MapActionMenu key={menuAnchor.kind === 'fairy' ? menuAnchor.fairyId : menuAnchor.hex} anchor={menuAnchor} onClose={closeMenu}
                        onSettings={menuAnchor.kind === 'village' && menuAnchor.hex === user?.village?.hex_id ? () => setVillageSettingsHex(menuAnchor.hex) : undefined}
                        hasBagItems={!!menuFairy?.has_bag_items} bagFull={!!menuFairy?.bag_full} onBag={fairyId => setFairyPanel({kind: 'bag', fairyId})}
                        onReturnHome={user?.village?.hex_id && menuFairy?.stay_village && menuFairy.stay_village.hex_id !== user.village.hex_id ? returnHome : undefined}
                        onHarvest={() => runMapAction('harvest')} onMove={() => runMapAction('station')} />
                )}
                {travel && <CharacterTravelModal key={travel.hex} hex={travel.hex} initialFairy={travel.fairy} returnHome={travel.returnHome}
                    onClose={() => setTravel(null)} onReselectDestination={fairy => {
                        setTravel(null);
                        pickForFairy(fairy, 'station');
                    }} />}
                <div inert={travelOpen} className="world-hud absolute top-[max(0.75rem,env(safe-area-inset-top))] right-[max(0.75rem,env(safe-area-inset-right))] z-10 flex items-center">
                    <WorldMapGuide />
                    <Link to="/" onClick={onLeaveClick('/')} aria-label="トップページへ" title="トップページへ"
                        className="group grid size-11 place-items-center rounded-full focus-visible:outline-2 focus-visible:outline-amber-600">
                        <span className="grid size-7 place-items-center rounded-full border border-[#d4b77c] bg-[#473b30] text-[#d4b77c] shadow-sm group-hover:text-white">
                            <svg aria-hidden="true" className="size-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round">
                                <path d="m3 10 9-7 9 7M5 9v12h5v-7h4v7h5V9"/>
                            </svg>
                        </span>
                    </Link>
                </div>
                {/* /worldでは初回入村を優先し、続いて最初の妖精または購入済みの枠を設定する。 */}
                {nameNotice && nameNotice.owner === user?.id ? (
                    <SocialDialog title="村名のお知らせ" close={clearNameNotice}>
                        <p>{nameNotice.message}</p>
                        <div className="mt-4 text-right"><button type="button" className="world-primary-button" onClick={clearNameNotice}>確認しました</button></div>
                    </SocialDialog>
                ) : needsVillage ? (
                    <VillageSelectionPanel hex={candidateHex} onCancel={() => setCandidateHex(null)} />
                ) : user?.village_naming_pending && user.village?.hex_id ? (
                    <VillageNamingDialog key={`naming-${user.village.hex_id}`} hex={user.village.hex_id} />
                ) : (
                    <CharacterCreationModal />
                )}
                <div inert={travelOpen} className="world-hud pointer-events-none absolute inset-x-0 bottom-0 top-[max(10px,env(safe-area-inset-top))] z-10">
                    <div className={`flex justify-start pl-[max(calc(0.85rem_-_5px),env(safe-area-inset-left))] pr-[calc(5.5rem_+_max(0.75rem,env(safe-area-inset-right))_+_4px)] z-[10] transition-all duration-1000 ease-in-out
                    ${
                        isLeaveToWorld
                            ? "-translate-y-[150px] opacity-0"
                            : isEnterToWorld
                                ? "translate-y-0 delay-500 opacity-100"
                                : "-translate-y-[150px] opacity-0"
                    }
    `}>
                        {user && <div className="pointer-events-auto min-w-0 overflow-x-auto rounded-lg border border-[#cba765] bg-gradient-to-b from-[#66563d] to-[#352b21] p-1 text-[#fff2ce] shadow-md">
                            <TopPanel profileId={canOpenInventory ? user?.id : undefined} unreadCount={expeditions.unreadCount} onJournalClick={canOpenInventory ? () => openExpedition({kind:'board'}) : undefined}
                                hasActiveTrips={expeditions.trips.some(isMyActiveTrip)}
                                warehouseOverCapacity={warehouse.overCapacity}
                                onHomeVillageClick={canOpenInventory && user.village?.hex_id ? () => {
                                    clearFairySelection();
                                    useWorldUIStore.getState().setBottomPanelOpen(true);
                                    openVillageInfo(user.village.hex_id);
                                } : undefined}
                                onSettingsClick={canOpenInventory ? () => setSettingsOpen(true) : undefined}
                                onCollectionClick={canOpenInventory ? () => setCollectionOpen(true) : undefined}
                                onFairiesClick={canOpenInventory ? () => setFairiesOpen(true) : undefined}
                                onInventoryClick={canOpenInventory ? () => setInventoryOpen(true) : undefined} onShopClick={() => toggleShop(true)} />
                        </div>}
                    </div>

                    {/* 入村中は地図を広く使い、通常のマス情報は入村後に表示する。 */}
                    {!needsVillage && <BottomPanel fairyPanel={fairyPanel} onFairyPanel={setFairyPanel} onPick={pickForFairy} onReturnHome={returnHome} cancelPick={()=>setSelection(null)} onTrip={id=>openExpedition({kind:'trip',id})} trips={expeditions.trips} onShop={()=>toggleShop(true)}/>}
                </div>
                {canOpenInventory && inventoryOpen && <InventoryModal key={user.id} userId={user.id} stockRevision={warehouse.revision} onUsage={warehouse.updateUsage}
                    onLoginBonus={() => setBonusOpen(true)} onClose={() => setInventoryOpen(false)} />}
                {canOpenInventory && collectionOpen && <HarvestCollection close={() => setCollectionOpen(false)}/>}
                {villageSettingsHex && villageSettingsHex === user?.village?.hex_id && <VillageSettings key={villageSettingsHex} hex={villageSettingsHex} close={() => setVillageSettingsHex(null)}/>}
                {canOpenInventory && settingsOpen && <WorldSettings close={() => setSettingsOpen(false)}/>}
                {canOpenInventory && fairiesOpen && <FairyDetailsModal fairies={characters} trips={expeditions.trips} clockOffset={expeditions.offset}
                    onReturnHome={returnHome} onClose={() => setFairiesOpen(false)} onShop={() => { setFairiesOpen(false); toggleShop(true); }} />}
                {expedition && canOpenInventory && <ExpeditionModal onBag={fairyId => {openExpedition(null); clearFairySelection(); setFairyPanel({kind:'bag', fairyId});}}
                    onShowFairy={id=>{openExpedition(null);setMenuAnchor(null);setMapFairy(id);}} screen={expedition} open={openExpedition} close={()=>openExpedition(null)} {...expeditions}/>}
                {shopOpen && <ShopModal userId={user.id} onClose={() => toggleShop(false)}/>}
                {user && !user.profile_setup_required && <LoginBonus owner={user.id} open={bonusOpen}
                    canAnnounce={canOpenInventory && !user.village_naming_pending && !nameNotice && !shopOpen && !inventoryOpen && !collectionOpen && !settingsOpen && !villageSettingsHex && !fairiesOpen && !expedition && !travelOpen}
                    onClose={() => setBonusOpen(false)} onReceipt={setBonusDate}/>}
            </div>
            </WorldSocialProvider>
        </WorldMapProvider>
    );
}
