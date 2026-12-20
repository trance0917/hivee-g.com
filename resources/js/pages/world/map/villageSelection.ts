import { cellToBoundary, cellsToMultiPolygon, gridDisk, isValidCell } from 'h3-js';
import type { Map as WorldMap } from 'maplibre-gl';
import type { FeatureCollection, MultiPolygon, Polygon } from 'geojson';
import type { RegisteredHex } from './registeredHexLayer';

type Cell = Pick<RegisteredHex, 'hex_id' | 'center_hex_id' | 'can_found'>;

/** 表示とクリックに同じ判定を使う。地形だけでは開村可否を推測しない。 */
export function villageChoice(cell: Cell) {
    if (cell.center_hex_id && isValidCell(cell.center_hex_id)) {
        return { center: cell.center_hex_id, color: '#468dde' };
    }
    if (cell.center_hex_id === null && cell.can_found === true) {
        return { center: cell.hex_id, color: '#8ee4a1' };
    }
    // 広域表示で選択不可の外周が目立ちすぎないよう、淡いグレーにする。
    return { center: null, color: '#c5c9cc' };
}

/** 開村候補は隣接6マス、既存村は実際に所属する土地だけを囲む。旧来の1マス村にも対応する。 */
export function villageArea(cells: Cell[], center: string) {
    const origin = cells.find(cell => cell.hex_id === center);
    if (!origin || villageChoice(origin).center !== center) return;
    const existing = origin.center_hex_id === center;
    const members = existing
        ? cells.filter(cell => cell.center_hex_id === center).map(cell => cell.hex_id)
        : gridDisk(center, 1);
    // 外周の発光に内側の境界線を含めず、中央だけを金色で示す。
    const outline = cellsToMultiPolygon(members, true);
    const data: FeatureCollection<MultiPolygon | Polygon> = {
        type: 'FeatureCollection',
        features: [
            { type: 'Feature', properties: { center: false }, geometry: { type: 'MultiPolygon', coordinates: outline } },
            { type: 'Feature', properties: { center: true }, geometry: { type: 'Polygon', coordinates: [cellToBoundary(center, true)] } },
        ],
    };
    return { data, outline, existing };
}

const SOURCE = 'village-selection';
const HALO = SOURCE + '-halo';
const EDGE = SOURCE + '-edge';

/** 確認中だけ村の全体を明るくする。地形や通常の所属村ハイライトには手を加えない。 */
export function highlightVillage(map: WorldMap, area: NonNullable<ReturnType<typeof villageArea>>) {
    map.addSource(SOURCE, { type: 'geojson', data: area.data, tolerance: 0 });
    map.addLayer({
        id: SOURCE, type: 'fill', source: SOURCE,
        paint: {
            'fill-color': ['case', ['==', ['get', 'center'], true], '#ffda70', area.existing ? '#9cd6ff' : '#9ef3b7'],
            'fill-opacity': 0.52,
        },
    }, 'hex-fill');
    map.addLayer({
        id: HALO, type: 'line', source: SOURCE,
        paint: {
            'line-color': ['case', ['==', ['get', 'center'], true], '#d2962a', area.existing ? '#2b86ea' : '#009e63'],
            'line-width': 14, 'line-blur': 8, 'line-opacity': 0.93,
        },
    }, 'hex-fill');
    map.addLayer({
        id: EDGE, type: 'line', source: SOURCE,
        paint: { 'line-color': '#fff9da', 'line-width': 2 },
    }, 'hex-fill');
    return () => {
        if (!map.getSource(SOURCE)) return;
        map.removeLayer(EDGE);
        map.removeLayer(HALO);
        map.removeLayer(SOURCE);
        map.removeSource(SOURCE);
    };
}
