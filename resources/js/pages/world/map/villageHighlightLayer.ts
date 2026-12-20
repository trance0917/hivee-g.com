import { isValidCell } from 'h3-js';
import { cellRing } from './cellRing';
import type { GeoJSONSource, Map as MapLibreMap } from 'maplibre-gl';
import type { Feature, FeatureCollection, Polygon } from 'geojson';

type Highlight = 'home' | 'stationed' | 'both';
const LAYER_ID = 'village-highlight';
const BAND_COUNT = 24;
const OUTER_BANDS = 16;
const OUTER_REACH = 0.24;
const colors = {
    home: [91, 215, 110],
    stationed: [68, 158, 255],
};

function createGlow(hexId: string, kind: Highlight) {
    // H3の輪郭を中心へ少しずつ縮め、地形色の上に重ねる細い帯を作る。
    const ring = cellRing(hexId);
    const rings = Array.from({ length: BAND_COUNT + 1 }, (_, index) => ring(1 - 0.34 * index / BAND_COUNT));

    // 高い村も地面との境界から光が広がる。地形の高さ・上面のタップ領域は変更しない。
    // px固定の影を重ねず、H3半径に比例させてズームやピッチに追従させる。
    const edgeColor = kind === 'stationed' ? colors.stationed : colors.home;
    let previous = rings[0];
    const exterior = Array.from({ length: OUTER_BANDS }, (_, index): Feature<Polygon> => {
        const inner = previous;
        previous = ring(1 + OUTER_REACH * (index + 1) / OUTER_BANDS);
        // 外側ほど緩やかに透明にし、隣の村の色や白い境界線を残す。
        const t = (index + 0.5) / OUTER_BANDS;
        const opacity = 0.48 * (1 - t) ** 2;
        return {
            type: 'Feature',
            properties: { color: `rgba(${edgeColor.join(', ')}, ${opacity})` },
            geometry: { type: 'Polygon', coordinates: [previous, [...inner].reverse()] },
        };
    });
    const interior = rings.map((outer, index): Feature<Polygon> => {
        const inner = rings[index + 1];
        const distance = index / BAND_COUNT;
        const fade = 1 - distance * distance * (3 - 2 * distance);
        // 両方に該当するセルは緑の縁から青へ変化させる。
        const mix = kind === 'both' ? Math.min(1, distance * 1.6) : Number(kind === 'stationed');
        const [red, green, blue] = colors.home.map((channel, i) => Math.round(
            channel * (1 - mix) + colors.stationed[i] * mix,
        ));
        return {
            type: 'Feature',
            properties: { color: `rgba(${red}, ${green}, ${blue}, ${(kind === 'both' ? 0.18 : 0.12) + 0.53 * fade})` },
            geometry: {
                type: 'Polygon',
                coordinates: inner ? [outer, [...inner].reverse()] : [outer],
            },
        };
    });
    return { exterior, interior };
}

/** 対象のセルが変わったときだけグラデーションの地形データを更新する。 */
export function attachVillageHighlights(map: MapLibreMap) {
    const data: FeatureCollection<Polygon> = { type: 'FeatureCollection', features: [] };
    // 細い外周の帯が簡略化で欠けないようにする。対象は所属村と所有妖精の関係する少数のマスに限る。
    map.addSource(LAYER_ID, { type: 'geojson', data, tolerance: 0 });
    map.addLayer({
        id: LAYER_ID,
        type: 'fill',
        source: LAYER_ID,
        filter: ['has', 'color'],
        // 帯の境目を二重にぼかさず、面全体を一続きに見せる。
        paint: { 'fill-color': ['to-color', ['get', 'color']], 'fill-antialias': false },
    }, 'hex-fill');
    // 選択色の上に内側の破線を描く。所属・駐屯の縁取りと同じマスでも区別できる。
    const halo = 'travel-destination-halo';
    map.addLayer({
        id: halo,
        type: 'line',
        source: LAYER_ID,
        filter: ['has', 'destination'],
        paint: {
            'line-color': '#d4a4ff', 'line-width': 10, 'line-blur': 5, 'line-opacity': 0.22,
            'line-opacity-transition': { duration: 1400, delay: 0 },
        },
    });
    map.addLayer({
        id: 'travel-destinations',
        type: 'line',
        source: LAYER_ID,
        filter: ['has', 'destination'],
        paint: { 'line-color': '#8b49ba', 'line-width': 3, 'line-dasharray': [2, 1.5] },
    });

    let lastHighlights = '';
    let hasDestinations = false;
    let timer: number | undefined;
    const motion = window.matchMedia('(prefers-reduced-motion: reduce)');

    // 明滅はMapLibreの色遷移に任せ、毎フレーム地形データを作り直さない。
    function syncPulse() {
        window.clearInterval(timer);
        map.setPaintProperty(halo, 'line-opacity', 0.22);
        if (!hasDestinations || document.hidden || motion.matches) return;
        let bright = true;
        const pulse = () => {
            map.setPaintProperty(halo, 'line-opacity', bright ? 0.85 : 0.22);
            bright = !bright;
        };
        pulse();
        timer = window.setInterval(pulse, 1500);
    }
    motion.addEventListener('change', syncPulse);
    document.addEventListener('visibilitychange', syncPulse);

    function update(homeHex: string | null, stationedHexes: string[], destinationHexes: string[]) {
        const highlights = new Map<string, Highlight>();
        if (homeHex && isValidCell(homeHex)) highlights.set(homeHex, 'home');
        for (const hexId of stationedHexes) {
            if (isValidCell(hexId)) highlights.set(hexId, hexId === homeHex ? 'both' : 'stationed');
        }

        const destinations = [...new Set(destinationHexes.filter(hex => typeof hex === 'string' && isValidCell(hex)))];
        const next = JSON.stringify([[...highlights], destinations]);
        if (next === lastHighlights) return;
        lastHighlights = next;
        if (hasDestinations !== (destinations.length > 0)) {
            hasDestinations = destinations.length > 0;
            syncPulse();
        }
        const glows = [...highlights].map(([hexId, kind]) => createGlow(hexId, kind));
        map.getSource<GeoJSONSource>(LAYER_ID)?.setData({
            type: 'FeatureCollection',
            features: [
                // 隣接した村でも各マス自身の緑・青を優先するため、外の光からまとめて描く。
                ...glows.flatMap(glow => glow.exterior),
                ...glows.flatMap(glow => glow.interior),
                ...destinations.map((hex): Feature<Polygon> => ({
                    type: 'Feature',
                    properties: { destination: true },
                    geometry: { type: 'Polygon', coordinates: [cellRing(hex)(0.8)] },
                })),
            ],
        });
    }

    return {
        update,
        dispose() {
            window.clearInterval(timer);
            motion.removeEventListener('change', syncPulse);
            document.removeEventListener('visibilitychange', syncPulse);
        },
    };
}
