import * as maplibregl from 'maplibre-gl';
import type { FeatureCollection, Polygon } from 'geojson';
import { cellRing } from './cellRing';

// const BG_SOURCE = 'bg-grid';
const SELECTED_SOURCE = 'hex-grid';

const BAND_COUNT = 16;

/** マップのload後、レイヤーを作る（React側には置かない）。 */
export function addH3Layers(map: maplibregl.Map): void {
    // if (!map.getSource(BG_SOURCE)) {
    //     map.addSource(BG_SOURCE, {
    //         type: 'geojson',
    //         data: collection([]),
    //     });
    //     map.addLayer({
    //         id: 'bg-grid-line',
    //         type: 'line',
    //         source: BG_SOURCE,
    //         minzoom: BG_GRID_MIN_ZOOM,
    //         paint: { 'line-color': '#ef4444', 'line-width': 1, 'line-opacity': 0.6 },
    //     });
    // }

    if (!map.getSource(SELECTED_SOURCE)) {
        map.addSource(SELECTED_SOURCE, {
            type: 'geojson',
            data: { type: 'FeatureCollection', features: [] },
            tolerance: 0,
        });
        map.addLayer({
            id: 'hex-fill',
            type: 'fill',
            source: SELECTED_SOURCE,
            paint: {
                'fill-color': '#3b82f6',
                'fill-opacity': ['number', ['feature-state', 'opacity'], 0],
                'fill-antialias': false,
            },
        });
    }
}

/** 見えている範囲の背景ハニカムだけを生成。低ズームでは空にして処理を節約。 */
export function updateVisibleGrid(map: maplibregl.Map): void {
    // const source = map.getSource(BG_SOURCE) as maplibregl.GeoJSONSource | undefined;
    // if (!source) return;
    //
    // if (map.getZoom() < BG_GRID_MIN_ZOOM) {
    //     source.setData(collection([]));
    //     return;
    // }
    //
    // const bounds = map.getBounds();
    // const ring = [
    //     [bounds.getWest(), bounds.getNorth()],
    //     [bounds.getEast(), bounds.getNorth()],
    //     [bounds.getEast(), bounds.getSouth()],
    //     [bounds.getWest(), bounds.getSouth()],
    //     [bounds.getWest(), bounds.getNorth()],
    // ];
    // const hexes = polygonToCells([ring], H3_RESOLUTION, true);
    // source.setData(collection(hexes));
}

/** 選択レイヤー全体を置き換え、現在のセルだけを描画する。 */
export function updateSelectedGrid(map: maplibregl.Map, activeHex: string | null): () => void {
    const source = map.getSource(SELECTED_SOURCE) as maplibregl.GeoJSONSource | undefined;
    if (!source || !activeHex) {
        source?.setData({ type: 'FeatureCollection', features: [] });
        return () => {};
    }
    // 内側から外側へ隣接する帯を一度だけ生成する。アニメーション中は透明度のみを更新。
    const ring = cellRing(activeHex);
    const rings = Array.from({ length: BAND_COUNT }, (_, i) => ring((i + 1) / BAND_COUNT));
    const data: FeatureCollection<Polygon> = {
        type: 'FeatureCollection',
        features: rings.map((outer, i) => ({
            type: 'Feature',
            id: i,
            properties: { id: activeHex },
            geometry: { type: 'Polygon', coordinates: i ? [outer, [...rings[i - 1]].reverse()] : [outer] },
        })),
    };
    source.setData(data);

    const start = performance.now();
    const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const opacity = new Array<number>(BAND_COUNT);
    let frame = 0;
    function reveal(now: number) {
        const progress = motion.matches ? 1 : Math.min(1, (now - start) / 520);
        for (let i = 0; i < BAND_COUNT; i++) {
            // 各帯を少しずつ遅らせてフェードし、縁まで達すると元の選択色に落ち着く。
            const t = Math.min(1, Math.max(0, (progress - 0.62 * i / (BAND_COUNT - 1)) / 0.38));
            const value = 0.4 * t * t * (3 - 2 * t);
            if (opacity[i] === value) continue;
            opacity[i] = value;
            map.setFeatureState({ source: SELECTED_SOURCE, id: i }, { opacity: value });
        }
        if (progress < 1) frame = requestAnimationFrame(reveal);
    }
    reveal(start);
    return () => cancelAnimationFrame(frame);
}
