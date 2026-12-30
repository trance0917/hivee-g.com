import { cellToBoundary, cellToLatLng } from 'h3-js';
import type { FlyToOptions, Map } from 'maplibre-gl';
import { useWorldStore } from '../stores/useWorldStore';
import { useWorldUIStore } from '../stores/useWorldUIStore';
import { villageProjector } from './villageSurface';

export type MapMenuAnchor = {
    x: number;
    y: number;
    cellWidth: number;
} & ({ kind: 'village'; hex: string; canStation: boolean } | { kind: 'fairy'; fairyId: number; name: string; feetOffset: number });

// 日付変更線でも、選んだ村と各頂点を同じ地図コピーに投影する。
function nearestLongitude(lng: number, reference: number): number {
    return lng + 360 * Math.round((reference - lng) / 360);
}

/** 募集の旗は収穫先の西の角から中心へ四分の一寄せる。 */
export function recruitmentMarkerPosition(hex: string): [number, number] {
    const [lat, lng] = cellToLatLng(hex);
    const corners = cellToBoundary(hex).map(([y, x]) => [nearestLongitude(x, lng), y]);
    const [west, y] = corners.reduce((left, corner) => corner[0] < left[0] ? corner : left);
    return [lng + (west - lng) * 0.75, lat + (y - lat) * 0.75];
}

function cellCenter(hex: string, reference: number): [number, number] {
    const [lat, lng] = cellToLatLng(hex);
    return [nearestLongitude(lng, reference), lat];
}

export function projectedCellWidth(map: Map, hex: string, longitude: number): number {
    const xs = cellToBoundary(hex).map(([lat, lng]) => map.project([nearestLongitude(lng, longitude), lat]).x);
    return Math.max(...xs) - Math.min(...xs);
}

export function openVillageInfo(hex: string): void {
    useWorldStore.getState().setActiveHex(hex);
    useWorldUIStore.getState().openWindow('hexInfo');
}

export function selectVillageOnMap(map: Map, hex: string, longitude: number, canStation: boolean | null, camera?: FlyToOptions): void {
    openVillageInfo(hex);
    if (canStation === null) return;
    // 余白の指定がない辺も、中央への移動量を有限値に保つ。
    const { top = 0, right = 0, bottom = 0, left = 0 } = map.getPadding();
    // 所属村の初期表示用paddingは不要。経路表示などで余白があれば維持しつつ、今回の目的地だけを画面中央に合わせる。
    const view = { center: cellCenter(hex, longitude), offset: [(right - left) / 2, (bottom - top) / 2] as [number, number] };
    const menu = { villageMenuHex: hex, canStation };
    if (camera) map.flyTo({ ...camera, ...view }, menu);
    else map.easeTo({ ...view, duration: 320 }, menu);
}

export function villageMenuAtDestination(map: Map, hex: string, canStation: boolean, height = 0): MapMenuAnchor | null {
    const center = cellCenter(hex, map.getCenter().lng);
    const { x, y } = map.project(center);
    const container = map.getContainer();
    // ドラッグ等でアニメーションが中断されてもmoveendは届く。到着してから開く。
    if (Math.hypot(x - container.clientWidth / 2, y - container.clientHeight / 2) > 2) return null;

    // カメラの到着は地表座標、丸い操作メニューの中心はマスの上面で判定する。
    const screen = villageProjector(map)(center, height);
    return { kind: 'village', hex, canStation, x: screen.x, y: screen.y, cellWidth: projectedCellWidth(map, hex, center[0]) };
}
