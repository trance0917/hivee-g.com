import { useEffect, useId, useState } from 'react';
import { travelDuration } from './travelDuration';
import PanelFrame from '@/pages/world/components/panels/PanelFrame';
import {OPEN_DIRECT_CHAT} from '../social/browserNotices';
import ChatPanel from '@/pages/world/components/panels/ChatPanel';
import { useCharacters, useUser } from '@/stores/useInitialDataStore';
import { useWorldMapController } from '../../context/WorldMapContext';
import { useExperienceSync } from '../../hooks/useExperienceSync';
import ExperienceGauge from './ExperienceGauge';
import {phase,type Trip} from '../expeditions/types';
import CharacterWeaponModal from './CharacterWeaponModal';
import HexInfoPanel from './HexInfoPanel';

const panelControlClass = 'rounded border border-amber-300/80 bg-amber-50/95 px-[7px] py-[2px] font-bold text-amber-950 shadow-sm hover:bg-white focus-visible:outline-2 focus-visible:outline-amber-700';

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
        <button type="button" className="grid size-[20px] shrink-0 place-items-center rounded border border-amber-300/80 bg-amber-50/95 text-sm leading-none font-bold text-amber-950 shadow-sm hover:bg-white focus-visible:outline-2 focus-visible:outline-amber-700 disabled:opacity-50"
            title={label} aria-label={label} disabled={disabled} onClick={onClick}>
            <span aria-hidden="true">⌖</span>
        </button>
    );
}

/** ワールド画面下部のUI。チャット75% + キャラクター情報25%。 */
export default function BottomPanel({onHarvest,onTrip,trips}: {onHarvest:(hex:string,id:number)=>void; onTrip:(id:number)=>void; trips:Trip[]}) {
    useExperienceSync();
    const village = useUser()?.village;
    const characters = useCharacters();
    const { focusVillage, resetView, ready } = useWorldMapController();
    const panelId = useId();
    // 表示と高さを別々に持ち、拡大中に閉じても同じ高さで開き直せるようにする。
    const [isOpen, setIsOpen] = useState(true);
    useEffect(() => {
        const showChat = () => setIsOpen(true);
        window.addEventListener(OPEN_DIRECT_CHAT, showChat);
        return () => window.removeEventListener(OPEN_DIRECT_CHAT, showChat);
    }, []);
    const [isExpanded, setIsExpanded] = useState(false);
    const [armory, setArmory] = useState<{ id: number; name: string } | null>(null);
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
                {/* フレームごと隠してもChatPanelはマウントしたままなので、受信・下書き・フィルターを維持する。 */}
                <div id={panelId} hidden={!isOpen}>
                    <PanelFrame isCenterDecoration={true}>
                        <div className={`grid grid-cols-[minmax(0,3fr)_minmax(0,1fr)] grid-rows-[minmax(0,1fr)] ${heightClass}`}>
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
                                    const trip = trips.find(t=>t.state!=='done' && t.members.some(m=>m.mine && m.id===character.id));
                                    return <div key={character.id}><ExperienceGauge name={character.name} level={character.level}
                                        percent={character.exp_progress_percent} kind="character" specialty={character.specialty}
                                        action={stay && <VillageFocusButton label={`${character.name}の滞在村を表示`}
                                            onClick={() => showOnMap(() => focusVillage([stay.longitude, stay.latitude]))} disabled={!ready} />} />
                                        {character.arrives_at && <TravelStatus name={character.destination_village?.display_name ?? '目的地'}
                                            arrivesAt={character.arrives_at} />}
                                        {trip && <button className={panelControlClass} onClick={()=>onTrip(trip.id)}>{phase[trip.state]}</button>}
                                        {stay && !trip && !character.arrives_at && <button type="button" className={panelControlClass}
                                            onClick={() => onHarvest(stay.hex_id,character.id)}>収穫</button>}
                                        <button type="button" className={`ml-1 ${panelControlClass}`}
                                            onClick={() => setArmory({ id: character.id, name: character.name })}>武器</button>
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
                        aria-expanded={isOpen} onClick={() => setIsOpen((open) => !open)}>
                        {isOpen ? '×' : <img className="w-[36px]" src="/assets/images/menu/icon-user.png" />}
                    </button>
                </div>
            </div>
            {armory && <CharacterWeaponModal key={armory.id} {...armory} onClose={() => setArmory(null)} />}
        </div>
    );
}
