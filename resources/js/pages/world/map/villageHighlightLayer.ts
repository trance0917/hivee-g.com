import { isValidCell } from 'h3-js';
import { cellRing } from './cellRing';
import type { GeoJSONSource, Map as MapLibreMap } from 'maplibre-gl';
import type { Feature, FeatureCollection, Polygon } from 'geojson';

type Highlight = 'home' | 'stationed' | 'both';
const LAYER_ID = 'village-highlight';
const BAND_COUNT = 24;
const colors = {
    home: [91, 215, 110],
    stationed: [68, 158, 255],
};

function createGlow(hexId: string, kind: Highlight): Feature<Polygon>[] {
    // H3の輪郭を中心へ少しずつ縮め、地形色の上に重ねる細い帯を作る。
    const ring = cellRing(hexId);
    const rings = Array.from({ length: BAND_COUNT + 1 }, (_, index) => ring(1 - 0.34 * index / BAND_COUNT));

    return rings.map((outer, index) => {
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
}

/** 対象のセルが変わったときだけグラデーションの地形データを更新する。 */
export function attachVillageHighlights(map: MapLibreMap) {
    const data: FeatureCollection<Polygon> = { type: 'FeatureCollection', features: [] };
    map.addSource(LAYER_ID, { type: 'geojson', data });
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
        for (const hexId of stationedHexes) highlights.set(hexId, hexId === homeHex ? 'both' : 'stationed');

        const destinations = [...new Set(destinationHexes.filter(hex => typeof hex === 'string' && isValidCell(hex)))];
        const next = JSON.stringify([[...highlights], destinations]);
        if (next === lastHighlights) return;
        lastHighlights = next;
        if (hasDestinations !== (destinations.length > 0)) {
            hasDestinations = destinations.length > 0;
            syncPulse();
        }
        map.getSource<GeoJSONSource>(LAYER_ID)?.setData({
            type: 'FeatureCollection',
            features: [
                ...[...highlights].flatMap(([hexId, kind]) => createGlow(hexId, kind)),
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
