import { useId, useState } from 'react';
import PanelFrame from '@/pages/world/components/panels/PanelFrame';
import ChatPanel from '@/pages/world/components/panels/ChatPanel';
import { useCharacters, useUser } from '@/stores/useInitialDataStore';
import { useExperienceSync } from '../../hooks/useExperienceSync';
import ExperienceGauge from './ExperienceGauge';

const controlClass = 'rounded border border-amber-300/80 bg-amber-50/95 px-[7px] py-[2px] font-bold text-amber-950 shadow-sm hover:bg-white focus-visible:outline-2 focus-visible:outline-amber-700';

/** ワールド画面下部のUI。チャット75% + キャラクター情報25%。 */
export default function BottomPanel() {
    useExperienceSync();
    const village = useUser()?.village;
    const characters = useCharacters();
    const panelId = useId();
    // 表示と高さを別々に持ち、拡大中に閉じても同じ高さで開き直せるようにする。
    const [isOpen, setIsOpen] = useState(true);
    const [isExpanded, setIsExpanded] = useState(false);
    const heightClass = isExpanded ? 'h-[calc(80dvh-3rem)]' : 'h-[min(200px,calc(80dvh-3rem))]';
    return (
        <div className="pointer-events-none absolute bottom-[10px] left-[10px] right-[10px] z-20">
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
                                percent={village.exp_progress_percent} kind="spiritTree" />}
                            {characters.map((character) => (
                                <ExperienceGauge key={character.id} name={character.name} level={character.level}
                                    percent={character.exp_progress_percent} kind="character" />
                            ))}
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
                    <button type="button" className={`pointer-events-auto ${controlClass}`} aria-controls={panelId}
                        onClick={() => setIsExpanded((expanded) => !expanded)}>
                        {isExpanded ? '－' : '＋'}
                    </button>
                )}
                <button type="button" className={`pointer-events-auto ${controlClass} ${
                    isOpen
                        ? ''
                        : 'pt-[5px] pb-[7px]'
                }`} aria-controls={panelId}
                    aria-expanded={isOpen} onClick={() => setIsOpen((open) => !open)}>
                    {isOpen ? '×' : <img className="w-[36px]" src="/assets/images/menu/icon-user.png" />}
                </button>
            </div>
        </div>
    );
}
