import { cellToBoundary, cellToLatLng } from 'h3-js';
import type { Map } from 'maplibre-gl';

export type VillageMenuAnchor = {
    hex: string;
    canStation: boolean;
    center: [number, number];
    x: number;
    y: number;
    cellWidth: number;
};

// 日付変更線でも、選んだ村と各頂点を同じ地図コピーに投影する。
function nearestLongitude(lng: number, reference: number): number {
    return lng + 360 * Math.round((reference - lng) / 360);
}

function cellCenter(hex: string, reference: number): [number, number] {
    const [lat, lng] = cellToLatLng(hex);
    return [nearestLongitude(lng, reference), lat];
}

export function centerVillageForMenu(map: Map, hex: string, clickLongitude: number, canStation: boolean): void {
    const { top, right, bottom, left } = map.getPadding();
    // 所属村の初期表示用paddingを維持しつつ、今回の目的地だけを画面中央に合わせる。
    map.easeTo({
        center: cellCenter(hex, clickLongitude),
        offset: [(right - left) / 2, (bottom - top) / 2],
        duration: 320,
    }, { villageMenuHex: hex, canStation });
}

export function villageMenuAtDestination(map: Map, hex: string, canStation: boolean): VillageMenuAnchor | null {
    const center = cellCenter(hex, map.getCenter().lng);
    const { x, y } = map.project(center);
    const container = map.getContainer();
    // ドラッグ等でアニメーションが中断されてもmoveendは届く。到着してから開く。
    if (Math.hypot(x - container.clientWidth / 2, y - container.clientHeight / 2) > 2) return null;

    const xs = cellToBoundary(hex).map(([lat, lng]) => map.project([nearestLongitude(lng, center[0]), lat]).x);
    return { hex, canStation, center, x, y, cellWidth: Math.max(...xs) - Math.min(...xs) };
}
