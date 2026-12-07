import { useCallback, useEffect, useState, type MouseEvent } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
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
import type {ExpeditionScreen} from './components/expeditions/types';
import VillageActionMenu from './components/VillageActionMenu';
import CharacterTravelModal from './components/panels/CharacterTravelModal';
import type { VillageMenuAnchor } from './map/villageMenuLayout';

import WorldSocialProvider from './components/social/WorldSocialProvider';
import WorldSettings from './components/settings/WorldSettings';
import TopPanel from '@/pages/world/components/panels/TopPanel';
import InventoryModal from './components/inventory/InventoryModal';
import LoginBonus from './components/LoginBonus';
import HarvestCollection from './components/HarvestCollection';
import FairyDetailsModal from './components/inventory/FairyDetailsModal';
import ShopModal from './components/shop/ShopModal';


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
    const [menuAnchor, setMenuAnchor] = useState<VillageMenuAnchor | null>(null);
    const [travelHex, setTravelHex] = useState<string | null>(null);
    const [expedition, openExpedition] = useState<ExpeditionScreen|null>(null);
    const expeditions = useExpeditions(canOpenInventory ? user?.id : undefined);
    const travelOpen = travelHex !== null;
    const closeVillageMenu = useCallback(() => setMenuAnchor(null), []);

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
        <WorldMapProvider>
            <WorldSocialProvider key={user?.id ?? 'guest'} userId={user?.village_id ? user.id : undefined}
                onResult={id => openExpedition({kind: 'board', tab: 'results', resultId: id})}>
            <div className="world-screen relative h-screen w-screen overflow-hidden">
                <WorldMap trips={expeditions.trips} clockOffset={expeditions.offset} onRecruit={target=>openExpedition({kind:'board',target})} cellSelectionLocked={!!expedition || travelOpen || shopOpen || inventoryOpen || fairiesOpen} onVillagePick={needsVillage ? setCandidateHex : undefined} onVillageMenu={setMenuAnchor} />
                {!needsVillage && menuAnchor && (
                    <VillageActionMenu key={menuAnchor.hex} village={menuAnchor} onClose={closeVillageMenu}
                        onHarvest={()=>openExpedition({kind:'form',hex:menuAnchor.hex})} onMove={() => setTravelHex(menuAnchor.hex)} />
                )}
                {travelHex && <CharacterTravelModal key={travelHex} hex={travelHex} onClose={() => setTravelHex(null)} />}
                <div inert={travelOpen} className="world-hud absolute top-[max(0.75rem,env(safe-area-inset-top))] right-[max(0.75rem,env(safe-area-inset-right))] z-10">
                    <WorldMapGuide />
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
                    <VillageNamingDialog key={user.village.hex_id} hex={user.village.hex_id} />
                ) : (
                    <CharacterCreationModal />
                )}
                <div inert={travelOpen} className="world-hud pointer-events-none absolute top-[15px] inset-0 z-10">
                    <div className={`flex justify-start pl-[max(0.85rem,env(safe-area-inset-left))] z-[10] transition-all duration-1000 ease-in-out
                    ${
                        isLeaveToWorld
                            ? "-translate-y-[150px] opacity-0"
                            : isEnterToWorld
                                ? "translate-y-0 delay-500 opacity-100"
                                : "-translate-y-[150px] opacity-0"
                    }
    `}>
                        <div className="pointer-events-auto max-w-[calc(100vw-2rem)] overflow-x-auto rounded-lg border border-[#cba765] bg-gradient-to-b from-[#66563d] to-[#352b21] p-1 text-[#fff2ce] shadow-md">
                            <TopPanel profileId={canOpenInventory ? user?.id : undefined} unreadCount={expeditions.unreadCount} onJournalClick={canOpenInventory ? () => openExpedition({kind:'board'}) : undefined}
                                onSettingsClick={canOpenInventory ? () => setSettingsOpen(true) : undefined}
                                onCollectionClick={canOpenInventory ? () => setCollectionOpen(true) : undefined}
                                onFairiesClick={canOpenInventory ? () => setFairiesOpen(true) : undefined}
                                onInventoryClick={canOpenInventory ? () => setInventoryOpen(true) : undefined} onLeaveClick={onLeaveClick('/')} onShopClick={user ? () => toggleShop(true) : undefined} />
                        </div>
                    </div>

                    {/* 入村中は地図を広く使い、通常のマス情報は入村後に表示する。 */}
                    {!needsVillage && <BottomPanel onHarvest={(hex,fairy)=>openExpedition({kind:'form',hex,fairy})} onTrip={id=>openExpedition({kind:'trip',id})} trips={expeditions.trips}/>}
                </div>
                {canOpenInventory && inventoryOpen && <InventoryModal key={user.id} userId={user.id} bonusDate={bonusDate}
                    onLoginBonus={() => setBonusOpen(true)} onClose={() => setInventoryOpen(false)} />}
                {canOpenInventory && collectionOpen && <HarvestCollection key={user.id} close={() => setCollectionOpen(false)}/>}
                {canOpenInventory && settingsOpen && <WorldSettings key={user.id} close={() => setSettingsOpen(false)}/>}
                {canOpenInventory && fairiesOpen && <FairyDetailsModal key={user.id} fairies={characters} trips={expeditions.trips} onClose={() => setFairiesOpen(false)} />}
                {expedition && canOpenInventory && <ExpeditionModal key={user.id} screen={expedition} open={openExpedition} close={()=>openExpedition(null)} {...expeditions}/>}
                {shopOpen && <ShopModal key={user.id} userId={user.id} onClose={() => toggleShop(false)}/>}
                {user && !user.profile_setup_required && <LoginBonus key={user.id} owner={user.id} open={bonusOpen}
                    canAnnounce={canOpenInventory && !user.village_naming_pending && !nameNotice && !shopOpen && !inventoryOpen && !collectionOpen && !settingsOpen && !fairiesOpen && !expedition && !travelOpen}
                    onClose={() => setBonusOpen(false)} onReceipt={setBonusDate}/>}
            </div>
            </WorldSocialProvider>
        </WorldMapProvider>
    );
}
