import { useEffect, useId, useState } from 'react';
import type {DestinationMode} from '../../hooks/useFairyDestinations';
import { travelDuration } from './travelDuration';
import PanelFrame from '@/pages/world/components/panels/PanelFrame';
import {OPEN_DIRECT_CHAT} from '../social/browserNotices';
import ChatPanel from '@/pages/world/components/panels/ChatPanel';
import { useCharacters, useUser } from '@/stores/useInitialDataStore';
import { useWorldMapController } from '../../context/WorldMapContext';
import { useExperienceSync } from '../../hooks/useExperienceSync';
import ExperienceGauge from './ExperienceGauge';
import {phase,type Trip} from '../expeditions/types';
import HexInfoPanel from './HexInfoPanel';
import { HarvestBagPanel } from '../inventory/FairyDetailsModal';

const panelControlClass = 'rounded border border-amber-300/80 bg-amber-50/95 px-[7px] py-[2px] font-bold text-amber-950 shadow-sm hover:bg-white focus-visible:outline-2 focus-visible:outline-amber-700';
const rowActionClass = 'grid size-[20px] shrink-0 place-items-center rounded border border-amber-300/80 bg-amber-50/95 text-sm leading-none font-bold text-amber-950 shadow-sm hover:bg-white focus-visible:outline-2 focus-visible:outline-amber-700 disabled:opacity-50 aria-expanded:bg-amber-200';

function TravelStatus({ name, arrivesAt }: { name: string; arrivesAt: string }) {
    const [now, setNow] = useState(Date.now);
    useEffect(() => {
        const timer = window.setInterval(() => setNow(Date.now()), 1000);
        return () => window.clearInterval(timer);
    }, []);
    const seconds = Math.max(0, Math.ceil((Date.parse(arrivesAt) - now) / 1000));
    return <p className="text-xs text-stone-700">{name}へ移動中 · {seconds ? '残り' + travelDuration(seconds) : '到着を確認中'}</p>;
}

function VillageFocusButton({ label, onClick, disabled }: { label: string; onClick: () => void; disabled: boolean }) {
    return (
        <button type="button" className={rowActionClass}
            title={label} aria-label={label} disabled={disabled} onClick={onClick}>
            <span aria-hidden="true">⌖</span>
        </button>
    );
}

/** ワールド画面下部のUI。チャット75% + キャラクター情報25%。 */
export default function BottomPanel({onPick,cancelPick,onTrip,trips,onShop}: {onPick:(id:number, mode:DestinationMode)=>void; cancelPick:()=>void; onTrip:(id:number)=>void; trips:Trip[]; onShop:()=>void}) {
    useExperienceSync();
    const village = useUser()?.village;
    const characters = useCharacters();
    const { focusVillage, resetView, ready } = useWorldMapController();
    const panelId = useId();
    const bagId = useId();
    const [bagOwnerId, setBagOwnerId] = useState<number | null>(null);
    const [actionId, setActionId] = useState<number | null>(null);
    const actionFairy = characters.find(c => c.id === actionId);
    const bagOwner = characters.find(character => character.id === bagOwnerId);
    const activeTrip = (id: number) => trips.find(trip => trip.state !== 'done' && trip.members.some(member => member.mine && !member.settled_at && member.id === id));
    const unavailable = actionFairy && (activeTrip(actionFairy.id) ? '遠征中' : actionFairy.destination_village ? '移動中' : '');
    function startPicking(mode: DestinationMode) {
        if (!actionFairy || unavailable) return;
        setActionId(null);
        onPick(actionFairy.id, mode);
    }
    // 表示と高さを別々に持ち、拡大中に閉じても同じ高さで開き直せるようにする。
    const [isOpen, setIsOpen] = useState(true);
    useEffect(() => {
        const showChat = () => setIsOpen(true);
        window.addEventListener(OPEN_DIRECT_CHAT, showChat);
        return () => window.removeEventListener(OPEN_DIRECT_CHAT, showChat);
    }, []);
    const [isExpanded, setIsExpanded] = useState(false);
    const heightClass = isExpanded ? 'h-[calc(80dvh-3rem)]' : 'h-[min(200px,calc(80dvh-3rem))]';

    function showOnMap(focus: () => void) {
        // 拡大中のチャットが移動先を覆わないように、通常の高さへ戻す。
        setIsExpanded(false);
        focus();
    }

    return (
        <div className="pointer-events-none absolute bottom-[10px] left-[10px] right-[10px] z-20">
            {/* 村情報はチャットの上に表示し、下部パネルを閉じたら一緒に隠す。 */}
            {isOpen && <HexInfoPanel expanded={isExpanded} trips={trips} />}
            <div className="relative">
                {isOpen && actionFairy && <div className="absolute right-0 bottom-full z-10 mb-6 w-[min(100%,19rem)]">
                    <PanelFrame title={actionFairy.name} onClose={()=>setActionId(null)}>
                        <div className="flex flex-wrap gap-2 px-2 pb-2 text-sm">
                            <button disabled={!!unavailable} className={panelControlClass+' disabled:opacity-45'} onClick={()=>startPicking('harvest')}><span aria-hidden="true">🌾 </span>採集に行く</button>
                            <button disabled={!!unavailable} className={panelControlClass+' disabled:opacity-45'} onClick={()=>startPicking('station')}><span aria-hidden="true">⚑ </span>駐屯地を移動する</button>
                            {unavailable && <small className="w-full">{unavailable}</small>}
                        </div>
                    </PanelFrame>
                </div>}
                {isOpen && bagOwner && <div id={bagId} role="region" aria-label={bagOwner.name + 'の収穫バッグ'}
                    className="absolute right-0 bottom-full z-10 mb-6 w-[min(100%,22rem)]">
                    <HarvestBagPanel key={bagOwner.id} fairy={bagOwner} trip={activeTrip(bagOwner.id)} expanded={isExpanded} onClose={() => setBagOwnerId(null)} onShop={() => { setBagOwnerId(null); onShop(); }} />
                </div>}
                {/* フレームごと隠してもChatPanelはマウントしたままなので、受信・下書き・フィルターを維持する。 */}
                <div id={panelId} hidden={!isOpen}>
                    <PanelFrame isCenterDecoration={true}>
                        <div className={`grid grid-cols-[minmax(0,3fr)_minmax(10.5rem,1fr)] grid-rows-[minmax(0,1fr)] ${heightClass}`}>
                            {/* 左側：チャット */}
                            <div className="min-h-0 min-w-0">
                                <ChatPanel isVisible={isOpen} />
                            </div>

                            {/* 右側：妖精と精霊樹の成長は初期データを表示。HP・体力は仮置き。 */}
                            <aside className="flex min-w-0 flex-col gap-[8px] overflow-y-auto border-l border-white/20 p-[10px] text-xs">
                                {village && <ExperienceGauge name={village.display_name} level={village.level}
                                    percent={village.exp_progress_percent} kind="spiritTree"
                                    action={<VillageFocusButton label="所属村へ戻る" onClick={() => showOnMap(resetView)} disabled={!ready} />} />}
                                {characters.map((character) => {
                                    const stay = character.stay_village;
                                    const trip = activeTrip(character.id);
                                    return <div key={character.id}><ExperienceGauge name={character.name} level={character.level}
                                        percent={character.exp_progress_percent} kind="character" specialty={character.specialty}
                                        action={<div className="flex shrink-0 items-center gap-1">
                                            <button type="button" className={rowActionClass + (character.has_bag_items ? '' : ' grayscale opacity-50')} aria-label={character.name + 'の収穫バッグ'}
                                                title={character.has_bag_items ? character.name + 'の収穫バッグ' : 'バッグは空です'} aria-expanded={bagOwnerId === character.id}
                                                aria-controls={bagOwnerId === character.id ? bagId : undefined}
                                                onClick={() => {cancelPick();setActionId(null);setBagOwnerId(id => id === character.id ? null : character.id);}}>
                                                <svg aria-hidden="true" viewBox="0 0 24 24" className="size-[14px]" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
                                                    <path d="m8 3 4 1 4-1-2 5h-4ZM9 8h6m-5 1c-2 2-6 6-6 9 0 3 4 3 8 3s8 0 8-3c0-3-4-7-6-9"/>
                                                </svg>
                                            </button>
                                            {stay && <VillageFocusButton label={`${character.name}の滞在村を表示`}
                                                onClick={() => { cancelPick(); setBagOwnerId(null); setActionId(character.id); showOnMap(() => focusVillage([stay.longitude, stay.latitude])); }} disabled={!ready} />}
                                        </div>} />
                                        {character.arrives_at && <TravelStatus name={character.destination_village?.display_name ?? '目的地'}
                                            arrivesAt={character.arrives_at} />}
                                        {trip && <button className={panelControlClass} onClick={()=>onTrip(trip.id)}>{phase[trip.state]}</button>}
                                    </div>;
                                })}
                            </aside>

                        </div>
                    </PanelFrame>
                </div>
                {/* 左右の幅を圧迫しないよう操作は枠の右下にまとめ、閉じた後も開くボタンを残す。 */}
                <div className={`mt-1 flex justify-end gap-1 absolute ${
                    isOpen
                        ? 'top-[-18px] right-[15px]'
                        : 'bottom-[0px] right-[5px]'
                }`}>
                    {isOpen && (
                        <button type="button" sound-effect="click-1" className={`pointer-events-auto ${panelControlClass}`} aria-controls={panelId}
                            onClick={() => setIsExpanded((expanded) => !expanded)}>
                            {isExpanded ? '－' : '＋'}
                        </button>
                    )}
                    <button type="button" sound-effect="click-1" className={`pointer-events-auto ${panelControlClass} ${
                        isOpen
                            ? ''
                            : 'pt-[5px] pb-[7px]'
                    }`} aria-controls={panelId}
                        aria-expanded={isOpen} onClick={() => { setBagOwnerId(null); setActionId(null); cancelPick(); setIsOpen((open) => !open); }}>
                        {isOpen ? '×' : <img className="w-[36px]" src="/assets/images/menu/icon-user.png" />}
                    </button>
                </div>
            </div>
        </div>
    );
}
