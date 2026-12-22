import { cellToBoundary, cellsToMultiPolygon, gridDisk, isValidCell } from 'h3-js';
import type { GeoJSONSource, Map as WorldMap } from 'maplibre-gl';
import type { FeatureCollection, MultiPolygon, Polygon } from 'geojson';
import type { RegisteredHex } from './registeredHexLayer';

type Cell = Pick<RegisteredHex, 'hex_id' | 'center_hex_id' | 'can_found'>;

/** 表示とクリックに同じ判定を使う。地形だけでは開村可否を推測しない。 */
export function villageChoice(cell: Cell) {
    if (cell.center_hex_id && isValidCell(cell.center_hex_id)) {
        return { center: cell.center_hex_id, kind: 'join' } as const;
    }
    if (cell.center_hex_id === null && cell.can_found === true) {
        return { center: cell.hex_id, kind: 'found' } as const;
    }
    // 広域表示でも選択不可の外周が目立たないよう、地形色のままにする。
    return { center: null, kind: null } as const;
}

// 周期の異なる波を重ねて、繰り返しの境目が見えない薄い霧を作る。
// 全候補で1枚を共有し、マスごとの画像や追加のポリゴンは作らない。
function foundingMist() {
    const size = 128;
    const data = new Uint8Array(size * size * 4);
    for (let y = 0; y < size; y++) {
        const v = y * 2 * Math.PI / size;
        for (let x = 0; x < size; x++) {
            const u = x * 2 * Math.PI / size;
            const wave = Math.sin(u + 2 * v + Math.sin(3 * u - v))
                + Math.cos(2 * u - v + Math.sin(u + 3 * v))
                + 0.5 * Math.sin(4 * u + 5 * v + 2 * Math.cos(3 * u));
            const i = 4 * (y * size + x);
            data[i] = 53;
            data[i + 1] = 232;
            data[i + 2] = 140;
            data[i + 3] = 100 + 33 * wave;
        }
    }
    return { width: size, height: size, data };
}

/** 村を探している間だけ、登録マスの同じ判定から入村の青と開村の緑を描き分ける。 */
export function attachVillageChoices(map: WorldMap, source: string) {
    const join = 'village-choice-join';
    const mist = 'village-choice-mist';
    const glow = 'village-choice-glow';
    const edge = 'village-choice-edge';
    map.addImage(mist, foundingMist());
    map.addLayer({
        id: join, type: 'fill', source, filter: ['==', ['get', 'choice'], 'join'],
        paint: { 'fill-color': '#468dde', 'fill-opacity': 0.68 },
    }, 'hex-fill');
    map.addLayer({
        id: mist, type: 'fill', source, filter: ['==', ['get', 'choice'], 'found'],
        paint: { 'fill-pattern': mist, 'fill-opacity': 0.8, 'fill-opacity-transition': { duration: 2100 } },
    }, 'hex-fill');
    // 光を輪郭の内側に寄せ、地図を引いても隣の川や山まで緑で覆わない。
    map.addLayer({
        id: glow, type: 'line', source, filter: ['==', ['get', 'choice'], 'found'],
        paint: {
            'line-color': '#00cf6b', 'line-opacity': 0.85,
            'line-width': ['interpolate', ['exponential', 2], ['zoom'], 8, 0.6, 14, 36],
            'line-blur': ['interpolate', ['exponential', 2], ['zoom'], 8, 0.6, 14, 32],
            'line-offset': ['interpolate', ['exponential', 2], ['zoom'], 8, 0.3, 14, 18],
        },
    }, 'hex-fill');
    // 地形自体が緑や青でも、縁のある候補を見分けられるようにする。
    map.addLayer({
        id: edge, type: 'line', source, filter: ['in', ['get', 'choice'], ['literal', ['join', 'found']]],
        paint: {
            // 広域では小さな候補にも緑の縁を残し、近づくと光の芯を明るくする。
            'line-color': ['interpolate', ['linear'], ['zoom'],
                10, ['case', ['==', ['get', 'choice'], 'join'], '#2471bf', '#16a669'],
                12, ['case', ['==', ['get', 'choice'], 'join'], '#2471bf', '#deffd5']],
            'line-width': ['interpolate', ['linear'], ['zoom'], 8, 0.35, 11, 1, 14, 1.7],
            'line-opacity': 0.82,
        },
    }, 'hex-fill');

    // 描画データを作り直さず、霧の濃さだけをゆっくり変える。動きを抑える設定では静止する。
    const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
    let timer: number | undefined;
    function syncMist() {
        window.clearInterval(timer);
        if (document.hidden || motion.matches) {
            map.setPaintProperty(mist, 'fill-opacity', 0.8);
            return;
        }
        let bright = false;
        const pulse = () => {
            bright = !bright;
            map.setPaintProperty(mist, 'fill-opacity', bright ? 1 : 0.55);
        };
        pulse();
        timer = window.setInterval(pulse, 2300);
    }
    motion.addEventListener('change', syncMist);
    document.addEventListener('visibilitychange', syncMist);
    syncMist();
    return () => {
        window.clearInterval(timer);
        motion.removeEventListener('change', syncMist);
        document.removeEventListener('visibilitychange', syncMist);
        if (!map.getLayer(edge)) return;
        for (const id of [edge, glow, mist, join]) map.removeLayer(id);
        map.removeImage(mist);
    };
}

/** 開村候補は隣接6マス、既存村は実際に所属する土地だけを囲む。旧来の1マス村にも対応する。 */
export function villageArea(cells: Cell[], center: string) {
    const origin = cells.find(cell => cell.hex_id === center);
    if (!origin || villageChoice(origin).center !== center) return;
    const existing = origin.center_hex_id === center;
    const members = existing
        ? cells.filter(cell => cell.center_hex_id === center).map(cell => cell.hex_id)
        : gridDisk(center, 1);
    return { ...villageGeometry(center, members), existing };
}

function villageGeometry(center: string, members: string[]) {
    // 外周の発光に内側の境界線を含めず、中央だけを金色で示す。
    const outline = cellsToMultiPolygon(members, true);
    const data: FeatureCollection<MultiPolygon | Polygon> = {
        type: 'FeatureCollection',
        features: [
            { type: 'Feature', properties: { center: false }, geometry: { type: 'MultiPolygon', coordinates: outline } },
            { type: 'Feature', properties: { center: true }, geometry: { type: 'Polygon', coordinates: [cellToBoundary(center, true)] } },
        ],
    };
    return { data, outline };
}

/** 通常マップには確定した領地だけを描く。接している村の境界が消えないよう中心ごとに結合する。 */
export function worldVillageAreas(cells: Cell[]): FeatureCollection<MultiPolygon | Polygon> {
    const groups = new Map<string, string[]>();
    for (const { hex_id, center_hex_id } of cells) {
        if (!center_hex_id) continue;
        const members = groups.get(center_hex_id);
        if (members) members.push(hex_id);
        else groups.set(center_hex_id, [hex_id]);
    }

    const features: FeatureCollection<MultiPolygon | Polygon>['features'] = [];
    for (const [center, members] of groups) {
        if (!members.includes(center)) continue;
        const [boundary, core] = villageGeometry(center, members).data.features;
        // 1マスだけの旧村には中心の金色を一度だけ重ねる。
        if (members.length > 1) features.push(boundary);
        features.push(core);
    }
    return { type: 'FeatureCollection', features };
}

// 通常時も確認時と同じ配色と輪郭を使い、広域では地形や目的地が見えるように光を絞る。
function addVillageLayers(map: WorldMap, source: string, before: string, mode: 'world' | 'join' | 'found') {
    const world = mode === 'world';
    map.addLayer({
        id: source, type: 'fill', source,
        paint: {
            'fill-color': ['case', ['==', ['get', 'center'], true], '#ffda70', mode === 'join' ? '#9cd6ff' : '#9ef3b7'],
            'fill-opacity': world ? ['interpolate', ['linear'], ['zoom'], 8, 0.10, 11, 0.24, 13, 0.40, 14, 0.46] : 0.52,
        },
    }, before);
    map.addLayer({
        id: source + '-halo', type: 'line', source,
        paint: {
            'line-color': ['case', ['==', ['get', 'center'], true], '#d2962a', mode === 'join' ? '#2b86ea' : '#009e63'],
            'line-width': world ? ['interpolate', ['linear'], ['zoom'], 8, 1.3, 11, 5, 13, 11, 14, 14] : 14,
            'line-blur': world ? ['interpolate', ['linear'], ['zoom'], 8, 0.7, 11, 3, 13, 6, 14, 8] : 8,
            'line-opacity': world ? 0.85 : 0.93,
        },
    }, before);
    map.addLayer({
        id: source + '-edge', type: 'line', source,
        paint: {
            'line-color': '#fff9da',
            'line-width': world ? ['interpolate', ['linear'], ['zoom'], 8, 0.2, 11, 0.7, 14, 1.8] : 2,
        },
    }, before);
}

const WORLD = 'world-village-areas';

/** 村の数にかかわらず地図全体で1つの描画データを共有し、移動時に中身だけを差し替える。 */
export function addWorldVillageAreas(map: WorldMap, before: string) {
    map.addSource(WORLD, { type: 'geojson', data: worldVillageAreas([]), tolerance: 0 });
    addVillageLayers(map, WORLD, before, 'world');
}

export function drawWorldVillageAreas(map: WorldMap, cells: Cell[]) {
    return map.getSource<GeoJSONSource>(WORLD)?.setData(worldVillageAreas(cells));
}

const SOURCE = 'village-selection';

/** 確認中だけ村の全体を明るくする。地形や通常の所属村ハイライトには手を加えない。 */
export function highlightVillage(map: WorldMap, area: NonNullable<ReturnType<typeof villageArea>>) {
    map.addSource(SOURCE, { type: 'geojson', data: area.data, tolerance: 0 });
    addVillageLayers(map, SOURCE, 'hex-fill', area.existing ? 'join' : 'found');
    return () => {
        if (!map.getSource(SOURCE)) return;
        map.removeLayer(SOURCE + '-edge');
        map.removeLayer(SOURCE + '-halo');
        map.removeLayer(SOURCE);
        map.removeSource(SOURCE);
    };
}
