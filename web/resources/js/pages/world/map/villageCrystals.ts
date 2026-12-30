import { cellToBoundary, cellToLatLng } from 'h3-js';
import { MercatorCoordinate, type Map as WorldMap } from 'maplibre-gl';
import { Group } from 'three';

const MODEL_URL = '/assets/images/map-markers/village-crystal.glb';

/** 精霊樹と同じ地図座標で描く。村が複数あってもGLBの形状・材質は1組を共有する。 */
export function createVillageCrystals(map: WorldMap, origin: MercatorCoordinate, load: (url: string, ready: (asset: Group) => void) => void) {
    const group = new Group();
    const units = origin.meterInMercatorCoordinateUnits();
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    let source: Group | undefined;
    let hexes: string[] = [];
    const markers = new Map<string, { model: Group; center: [number, number]; corners: [number, number][]; ratio: number }>();
    let bearing: number | undefined;

    function sync() {
        const wanted = new Set(hexes);
        for (const [hex, marker] of markers) {
            if (wanted.has(hex)) continue;
            group.remove(marker.model);
            markers.delete(hex);
        }
        if (!source) return;
        for (const hex of wanted) {
            if (markers.has(hex)) continue;
            const [lat, lng] = cellToLatLng(hex);
            const center = MercatorCoordinate.fromLngLat([lng, lat]);
            const ratio = center.meterInMercatorCoordinateUnits() / units;
            const corners: [number, number][] = cellToBoundary(hex).map(([y, x]) => {
                const corner = MercatorCoordinate.fromLngLat([x, y]);
                const dx = corner.x - center.x;
                // 頂点から少し内側に寄せ、隣のマスと重ならないようにする。
                return [(center.x - origin.x + 0.76 * (dx - Math.round(dx))) / units,
                    (center.y - origin.y + 0.76 * (corner.y - center.y)) / units];
            });
            const model = source.clone();
            model.scale.setScalar(140 * ratio);
            markers.set(hex, { model, center: [lng, lat], corners, ratio });
            group.add(model);
        }
        bearing = undefined;
        map.triggerRepaint();
    }

    function setHexes(next: string[]) {
        if (next === hexes) return;
        hexes = next;
        if (next.length && !source) load(MODEL_URL, asset => { source = asset; sync(); });
        sync();
    }

    function update(time: number, heights: ReadonlyMap<string, number>) {
        if (!markers.size) return false;
        const angle = map.getBearing() * Math.PI / 180;
        const leftDownX = -Math.cos(angle) - Math.sin(angle);
        const leftDownZ = Math.cos(angle) - Math.sin(angle);
        const bounds = map.getBounds();
        let visible = false;
        for (const [hex, { model, corners, center, ratio }] of markers) {
            if (bearing !== angle) {
                // 地図を回したときも、画面の左下方向に最も近いH3頂点を使う。
                const best = corners.reduce((a, b) => (b[0] - a[0]) * leftDownX + (b[1] - a[1]) * leftDownZ > 0 ? b : a);
                model.position.x = best[0];
                model.position.z = best[1];
            }
            model.visible = bounds.contains(center);
            if (!model.visible) continue;
            visible = true;
            const phase = reducedMotion.matches ? 0 : time * Math.PI / 2100;
            model.rotation.y = phase;
            // 浮遊の基準を村の上面に合わせる。成長後も同じ個体を利用する。
            model.position.y = ((heights.get(hex) ?? 0) + 98 + 12 * Math.sin(phase)) * ratio;
        }
        bearing = angle;
        return visible;
    }

    return { group, setHexes, update, animates: () => !reducedMotion.matches };
}
