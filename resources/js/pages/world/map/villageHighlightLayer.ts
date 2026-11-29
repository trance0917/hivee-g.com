import { cellToBoundary, cellToLatLng, isValidCell } from 'h3-js';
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
    const [lat, lng] = cellToLatLng(hexId);
    const boundary = cellToBoundary(hexId, true);
    const rings = Array.from({ length: BAND_COUNT + 1 }, (_, index) => {
        // H3の輪郭を中心へ少しずつ縮め、地形色の上に重ねる細い帯を作る。
        const scale = 1 - 0.34 * index / BAND_COUNT;
        const ring = boundary.map(([x, y]) => {
            const deltaLng = x - lng;
            return [lng + (deltaLng - 360 * Math.round(deltaLng / 360)) * scale, lat + (y - lat) * scale];
        });
        const first = ring[0];
        const last = ring[ring.length - 1];
        if (first[0] !== last[0] || first[1] !== last[1]) ring.push(first);
        return ring;
    });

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
        // 帯の境目を二重にぼかさず、面全体を一続きに見せる。
        paint: { 'fill-color': ['to-color', ['get', 'color']], 'fill-antialias': false },
    }, 'hex-fill');

    let lastHighlights = '';
    return (homeHex: string | null, stationedHexes: string[]) => {
        const highlights = new Map<string, Highlight>();
        if (homeHex && isValidCell(homeHex)) highlights.set(homeHex, 'home');
        for (const hexId of stationedHexes) highlights.set(hexId, hexId === homeHex ? 'both' : 'stationed');

        const next = JSON.stringify([...highlights]);
        if (next === lastHighlights) return;
        lastHighlights = next;
        map.getSource<GeoJSONSource>(LAYER_ID)?.setData({
            type: 'FeatureCollection',
            features: [...highlights].flatMap(([hexId, kind]) => createGlow(hexId, kind)),
        });
    };
}
