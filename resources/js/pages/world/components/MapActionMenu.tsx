import { useEffect, useRef, type CSSProperties } from 'react';
import type { MapMenuAnchor } from '../map/villageMenuLayout';
import { FairyActionIcon } from './FairyActionButtons';
import VillageSettingsIcon from './settings/VillageSettingsIcon';
import './VillageActionMenu.css';

export default function MapActionMenu({ anchor, onClose, onMove, onHarvest, onBag, hasBagItems, bagFull, onSettings, onReturnHome }: {
    anchor: MapMenuAnchor;
    onClose: () => void;
    onHarvest: () => void;
    onMove: () => void;
    onBag: (fairyId: number) => void;
    hasBagItems: boolean;
    bagFull: boolean;
    onSettings?: () => void;
    onReturnHome?: (fairyId: number) => void;
}) {
    const menu = useRef<HTMLDivElement>(null);

    useEffect(() => {
        function onPointerDown(event: PointerEvent) {
            if (event.target instanceof Node && !menu.current?.contains(event.target)) onClose();
        }
        function onKeyDown(event: KeyboardEvent) {
            if (event.key === 'Escape') onClose();
        }
        document.addEventListener('pointerdown', onPointerDown, true);
        document.addEventListener('keydown', onKeyDown);
        return () => {
            document.removeEventListener('pointerdown', onPointerDown, true);
            document.removeEventListener('keydown', onKeyDown);
        };
    }, [onClose]);

    const style = { left: anchor.x, top: anchor.y, '--cell-width': anchor.cellWidth + 'px' } as CSSProperties;
    function activate(action: () => void) {
        action();
        onClose();
    }
    const actions = anchor.kind === 'fairy' ? [
        { label: '駐屯地を移動する', angle: 0, icon: <FairyActionIcon action="station"/>, run: onMove },
        // 満杯でも移動・帰還・回収はできる。村から開く遠征には他の妖精も参加できる。
        { label: bagFull ? '採集に行く（バッグがいっぱいです）' : '採集に行く', disabled: bagFull, angle: 45, icon: <FairyActionIcon action="harvest"/>, run: onHarvest },
        { label: anchor.name + 'の収穫バッグ', angle: 90, icon: <FairyActionIcon action="bag" className="w-1/2"/>, empty: !hasBagItems, run: () => onBag(anchor.fairyId) },
        ...(onReturnHome ? [{ label: '所属村へ帰還', angle: 135, path: 'm3 11 9-8 9 8M5 10v11h5v-7h4v7h5V10', run: () => onReturnHome(anchor.fairyId) }] : []),
    ] : [
        { label: anchor.canStation ? 'この村へキャラクターを移動' : 'このマスには駐屯できません', disabled: !anchor.canStation,
            angle: 0, path: 'M5 21V3m0 1c5-4 9 4 15 0l-3 5 3 4c-6 4-10-4-15 0', run: onMove },
        { label: 'このマスへ収穫遠征', angle: 45, path: 'M4 21L18 5m-4 5c-2-3-1-6 1-8 2 3 2 5-1 8Zm-3 4c-3-1-5-4-4-7 3 1 5 4 4 7Zm-4 4c-3-1-5-3-5-6 3 0 5 3 5 6Zm6-6c3-3 6-3 9-2-1 3-5 5-9 2Zm-4 5c3-3 6-3 9-2-2 3-5 4-9 2Z', run: onHarvest },
        ...(onSettings ? [{label: '村の設定', angle: 180, icon: <VillageSettingsIcon className="w-1/2"/>, run: onSettings}] : []),
    ];

    return (
        <div ref={menu} role="group" aria-label={anchor.kind === 'fairy' ? anchor.name + 'の操作' : '選択した村の操作'} className="village-action-menu" style={style}>
            {anchor.kind === 'fairy' && <span className="absolute left-0 -translate-x-1/2 whitespace-nowrap rounded border border-amber-800/30 bg-amber-50/95 px-1.5 text-xs font-bold text-amber-950 shadow-sm"
                style={{ top: anchor.feetOffset + 5 }}>{anchor.name}</span>}
            {actions.map((action, index) => (
                <button key={action.label} type="button" title={'empty' in action && action.empty ? 'バッグは空です' : action.label}
                    aria-label={action.label} disabled={'disabled' in action && action.disabled} sound-effect="click-1"
                    className={'empty' in action && action.empty ? 'grayscale opacity-50' : undefined}
                    style={{ '--angle': action.angle + 'deg', animationDelay: index * 30 + 'ms' } as CSSProperties}
                    onClick={() => activate(action.run)}>
                    {'icon' in action ? action.icon : <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                        strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round" className="w-1/2">
                        <path d={action.path} />
                    </svg>}
                </button>
            ))}
        </div>
    );
}
