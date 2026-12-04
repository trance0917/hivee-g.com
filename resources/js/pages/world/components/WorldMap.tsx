import { useRef } from 'react';
import 'maplibre-gl/dist/maplibre-gl.css';
import { useWorldMap, type WorldMapInteractions } from '@/pages/world/hooks/useWorldMap';

/** マップ表示専用。ボタンやパネルはここへ入れない。 */
export default function WorldMap(interactions: WorldMapInteractions) {
    const containerRef = useRef<HTMLDivElement>(null);
    // 入村中だけクリック先を村の確認画面へ渡す。
    useWorldMap(containerRef, interactions);

    return <div ref={containerRef} className="h-full w-full" aria-label="ワールドマップ" />;
}
