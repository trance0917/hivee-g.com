import { useEffect, useRef, type CSSProperties } from 'react';
import { useWorldMapController } from '../context/WorldMapContext';
import type { VillageMenuAnchor } from '../map/villageMenuLayout';
import './VillageActionMenu.css';

export default function VillageActionMenu({ village, onClose }: {
    village: VillageMenuAnchor;
    onClose: () => void;
}) {
    const menu = useRef<HTMLDivElement>(null);
    const { focusVillage, zoomIn, zoomOut, resetView } = useWorldMapController();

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
        { label: 'この村を中央に表示', angle: 0, path: 'M12 2v4m0 12v4M2 12h4m12 0h4 M19 12a7 7 0 1 1-14 0 7 7 0 1 1 14 0Z', run: () => focusVillage(village.center) },
        { label: 'この村を拡大', angle: 45, path: 'M17 10a7 7 0 1 1-14 0 7 7 0 1 1 14 0ZM15 15l6 6M7 10h6m-3-3v6', run: () => zoomIn(village.center) },
        { label: 'この村を縮小', angle: 90, path: 'M17 10a7 7 0 1 1-14 0 7 7 0 1 1 14 0ZM15 15l6 6M7 10h6', run: () => zoomOut(village.center) },
        { label: '初期表示の位置へ戻る', angle: 135, path: 'm2 11 10-8 10 8M5 9v12h5v-7h4v7h5V9', run: resetView },
        { label: 'メニューを閉じる', angle: 180, path: 'm6 6 12 12M18 6 6 18' },
    ];

    return (
        <div ref={menu} role="group" aria-label="選択した村の操作" className="village-action-menu"
            style={{ left: village.x, top: village.y, '--cell-width': village.cellWidth + 'px' } as CSSProperties}>
            {actions.map(({ label, angle, path, run }, index) => (
                <button key={label} type="button" title={label} aria-label={label} sound-effect="click-1"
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
