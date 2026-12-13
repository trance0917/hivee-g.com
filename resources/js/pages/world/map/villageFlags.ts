import { cellToBoundary, cellToLatLng } from 'h3-js';
import type { Map as WorldMap } from 'maplibre-gl';
import type { RegisteredHex } from './registeredHexLayer';
import { BG_GRID_MIN_ZOOM, MAP_ZOOM, VILLAGE_FLAG_MIN_ZOOM } from './config';
import { villageProjector } from './villageSurface';

/** 地図を回転しても、村旗は画面に正対させてマスの中央下寄りに置く。 */
export function attachVillageFlags(map: WorldMap, cells: RegisteredHex[], heights: ReadonlyMap<string, number>) {
    const flags = cells.flatMap(cell => {
        if (!cell.flag_url) return [];
        const image = document.createElement('img');
        image.alt = '';
        image.className = 'pointer-events-none absolute left-0 top-0 rounded-sm border border-amber-900/50 bg-amber-50 object-contain shadow-sm';
        image.onerror = () => { image.hidden = true; };
        const [lat, lng] = cellToLatLng(cell.hex_id);
        return [{ image, url: cell.flag_url, lat, lng, corners: cellToBoundary(cell.hex_id), crystal: cell.has_village_items,
            height: heights.get(cell.hex_id) ?? 0 }];
    });
    if (!flags.length) return;
    const layer = document.createElement('div');
    layer.className = 'pointer-events-none absolute inset-0 overflow-hidden';
    map.getCanvasContainer().append(layer);

    function position() {
        const zoom = map.getZoom();
        layer.hidden = zoom < VILLAGE_FLAG_MIN_ZOOM;
        if (layer.hidden) return;
        const zoomOut = Math.min(1, Math.max(0, MAP_ZOOM - zoom));
        const magnification = 1.3 + 0.2 * zoomOut;
        const reference = map.getCenter().lng;
        const bounds = map.getBounds();
        // 頂点と中心を同じ高さで投影し、広域表示での村旗の最小サイズも維持する。
        const project = villageProjector(map);
        for (const { image, url, lat, lng, corners, crystal, height } of flags) {
            const longitude = lng + 360 * Math.round((reference - lng) / 360);
            if (!bounds.contains([longitude, lat])) {
                image.remove();
                continue;
            }
            if (!image.parentNode) {
                if (!image.src) image.src = url;
                layer.append(image);
            }
            const center = project([longitude, lat], height);
            const vertices = corners.map(([y, x]) => project([x + 360 * Math.round((longitude - x) / 360), y], height));
            const lowerLeft = vertices.reduce((a, b) => b.y - b.x > a.y - a.x ? b : a);
            const radius = Math.hypot(lowerLeft.x - center.x, lowerLeft.y - center.y);
            const baseSize = Math.round(radius * 0.34);
            const size = Math.min(42, Math.max(18, Math.round(baseSize * magnification)));
            const depth = Math.max(...vertices.map(point => point.y)) - center.y;
            const y = center.y + depth * 0.45;
            // 左下のクリスタルが近い場合だけ、旗を右へ逃がす。
            let x = center.x - depth * 0.08;
            // 広域ではクリスタルが非表示になるため、村旗だけが隣のマスへずれないようにする。
            if (crystal && zoom >= BG_GRID_MIN_ZOOM) {
                const crystalX = center.x + (lowerLeft.x - center.x) * 0.76;
                x = Math.max(x, crystalX + size);
            }
            image.width = image.height = size;
            image.style.transform = `translate(${x}px, ${y}px) translate(-50%, -50%)`;
        }
    }

    map.on('move', position);
    position();
    return () => {
        map.off('move', position);
        layer.remove();
    };
}
