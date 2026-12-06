import { useEffect, useRef, type CSSProperties } from 'react';
import { useWorldMapController } from '../context/WorldMapContext';
import type { VillageMenuAnchor } from '../map/villageMenuLayout';
import './VillageActionMenu.css';

export default function VillageActionMenu({ village, onClose, onMove, onHarvest }: {
    village: VillageMenuAnchor;
    onClose: () => void;
    onHarvest: () => void;
    onMove: () => void;
}) {
    const menu = useRef<HTMLDivElement>(null);
    const { zoomOut, resetView } = useWorldMapController();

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

    // 12時を0度として時計回り。機能を変更するときは該当する項目の動作だけを差し替える。
    const actions = [
        { label: village.canStation ? 'この村へキャラクターを移動' : 'このマスには駐屯できません', disabled: !village.canStation,
            angle: 0, path: 'M5 21V3m0 1c5-4 9 4 15 0l-3 5 3 4c-6 4-10-4-15 0', run: onMove },
        { label: 'このマスへ収穫遠征', angle: 45, path: 'M4 21L18 5m-4 5c-2-3-1-6 1-8 2 3 2 5-1 8Zm-3 4c-3-1-5-4-4-7 3 1 5 4 4 7Zm-4 4c-3-1-5-3-5-6 3 0 5 3 5 6Zm6-6c3-3 6-3 9-2-1 3-5 5-9 2Zm-4 5c3-3 6-3 9-2-2 3-5 4-9 2Z', run: onHarvest },
        { label: 'この村を縮小', angle: 90, path: 'M17 10a7 7 0 1 1-14 0 7 7 0 1 1 14 0ZM15 15l6 6M7 10h6', run: () => zoomOut(village.center) },
        { label: '初期表示の位置へ戻る', angle: 135, path: 'm2 11 10-8 10 8M5 9v12h5v-7h4v7h5V9', run: resetView },
        { label: 'メニューを閉じる', angle: 180, path: 'm6 6 12 12M18 6 6 18' },
    ];

    return (
        <div ref={menu} role="group" aria-label="選択した村の操作" className="village-action-menu"
            style={{ left: village.x, top: village.y, '--cell-width': village.cellWidth + 'px' } as CSSProperties}>
            {actions.map(({ label, angle, path, run, disabled }, index) => (
                <button key={label} type="button" title={label} aria-label={label} disabled={disabled} sound-effect={disabled ? undefined : 'click-1'}
                    style={{ '--angle': angle + 'deg', animationDelay: index * 30 + 'ms' } as CSSProperties}
                    onClick={() => {
                        run?.();
                        onClose();
                    }}>
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                        strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round" className="w-1/2">
                        <path d={path} />
                    </svg>
                </button>
            ))}
        </div>
    );
}
