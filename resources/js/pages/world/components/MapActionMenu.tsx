import { useEffect, useRef, type CSSProperties } from 'react';
import type { MapMenuAnchor } from '../map/villageMenuLayout';
import { FairyActionIcon } from './FairyActionButtons';
import './VillageActionMenu.css';

export default function MapActionMenu({ anchor, onClose, onMove, onHarvest, onBag, hasBagItems, onSettings }: {
    anchor: MapMenuAnchor;
    onClose: () => void;
    onHarvest: () => void;
    onMove: () => void;
    onBag: (fairyId: number) => void;
    hasBagItems: boolean;
    onSettings?: () => void;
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
        { label: '採集に行く', angle: 45, icon: <FairyActionIcon action="harvest"/>, run: onHarvest },
        { label: anchor.name + 'の収穫バッグ', angle: 90, icon: <FairyActionIcon action="bag" className="w-1/2"/>, empty: !hasBagItems, run: () => onBag(anchor.fairyId) },
    ] : [
        { label: anchor.canStation ? 'この村へキャラクターを移動' : 'このマスには駐屯できません', disabled: !anchor.canStation,
            angle: 0, path: 'M5 21V3m0 1c5-4 9 4 15 0l-3 5 3 4c-6 4-10-4-15 0', run: onMove },
        { label: 'このマスへ収穫遠征', angle: 45, path: 'M4 21L18 5m-4 5c-2-3-1-6 1-8 2 3 2 5-1 8Zm-3 4c-3-1-5-4-4-7 3 1 5 4 4 7Zm-4 4c-3-1-5-3-5-6 3 0 5 3 5 6Zm6-6c3-3 6-3 9-2-1 3-5 5-9 2Zm-4 5c3-3 6-3 9-2-2 3-5 4-9 2Z', run: onHarvest },
        ...(onSettings ? [{label: '村の設定', angle: 180, icon: <svg aria-hidden="true" viewBox="0 0 24 24" className="w-1/2" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinejoin="round">
            <path d="m9.5 4 .7-2h3.6l.7 2 1.8 1 2.2-.4 1.9 3.1-1.4 1.7v2.2l1.4 1.8-1.9 3.1-2.2-.4-1.8 1-.7 2h-3.6l-.7-2-1.8-1-2.2.4-1.9-3.1L5 11.6V9.4L3.6 7.7l1.9-3.1 2.2.4z" transform="translate(0 1.5)"/><circle cx="12" cy="12" r="3.2"/>
        </svg>, run: onSettings}] : []),
    ];

    return (
        <div ref={menu} role="group" aria-label={anchor.kind === 'fairy' ? anchor.name + 'の操作' : '選択した村の操作'} className="village-action-menu" style={style}>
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
