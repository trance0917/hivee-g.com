import { cellToBoundary, isValidCell } from 'h3-js';
import axios from 'axios';
import type { Map as MapLibreMap, GeoJSONSource } from 'maplibre-gl';
import type { Feature, FeatureCollection, Polygon } from 'geojson';
import { VILLAGE_STOCK_CHANGED } from '../villageStockEvents';
import { BG_GRID_MIN_ZOOM, MAP_MIN_ZOOM, MAP_ZOOM, VILLAGE_FLAG_MIN_ZOOM } from './config';
import { attachVillageChoices, villageChoice } from './villageSelection';
import { getTerrain, watchTerrain } from './terrainCache';
import { combineTerrain } from './terrainData';

/** MapSample3 と同じAPIレスポンス。 */
export type RegisteredHex = {
    hex_id: string;
    terrain_code: string;
    terrain_name: string;
    terrain_color: string;
    name?: string | null;
    flag_url?: string;
    is_developable?: boolean;
    // 表示用の実効値。移動・領地の確定はLaravelが再判定する。
    can_pass?: boolean;
    is_territory_eligible?: boolean;
    // 通常地図の駐屯可否。精霊樹のないマスにも駐屯できる。
    can_station?: boolean;
    // 通常の地図でも既存村の各マスに中心が付く。入村先を決めるときだけ開村可否も返る。
    center_hex_id?: string | null;
    can_found?: boolean;
    level?: number;
    has_village_items: boolean;
};

const SOURCE_ID = 'registered-hex';
const FILL_ID = 'registered-hex-fill';
export const RAISED_LAYER = 'registered-hex-raised';
const BORDER_ID = 'registered-hex-border';
export const DESTINATION_LAYER = 'fairy-destinations';
export const VILLAGE_FLAG_CHANGED = 'hivee:village-flag-changed';
const API_URL = '/api/world/villages';
const CELL_MARGIN_DEGREES = 0.012;
const PREFETCH_MARGIN_RATIO = 0.2;

type Bounds = { south: number; north: number; west: number; east: number };

function expandBounds(bounds: Bounds, latMargin: number, lngMargin: number): Bounds {
    return {
        south: Math.max(-90, bounds.south - latMargin),
        north: Math.min(90, bounds.north + latMargin),
        west: bounds.west - lngMargin,
        east: bounds.east + lngMargin,
    };
}

function containsBounds(outer: Bounds, inner: Bounds): boolean {
    if (outer.south > inner.south || outer.north < inner.north) return false;
    if (outer.east - outer.west >= 360) return true;

    // 同じ位置を別の世界コピーで見ている場合も、読み込み済みの範囲を使う。
    const shift = Math.round((outer.west + outer.east - inner.west - inner.east) / 720) * 360;
    return outer.west <= inner.west + shift && outer.east >= inner.east + shift;
}

function apiBounds(bounds: Bounds): Bounds {
    const width = bounds.east - bounds.west;
    if (width >= 360) return { ...bounds, west: -180, east: 180 };

    // 内部では連続した経度を使い、APIには日付変更線をまたぐ場合も±180°で渡す。
    const west = ((bounds.west + 180) % 360 + 360) % 360 - 180;
    const east = west + width;
    return { ...bounds, west, east: east > 180 ? east - 360 : east };
}

function isRegisteredHex(item: unknown): item is RegisteredHex {
    if (!item || typeof item !== 'object') return false;
    const data = item as Partial<RegisteredHex>;
    return typeof data.hex_id === 'string'
        && typeof data.terrain_color === 'string'
        && typeof data.terrain_code === 'string'
        && typeof data.terrain_name === 'string';
}

function createPolygon(item: RegisteredHex, height: number, selectingVillage: boolean): Feature<Polygon> {
    // GeoJSONに必要な [経度, 緯度] の順番で取得する。
    const ring = cellToBoundary(item.hex_id, true).map(([lng, lat]) => [lng, lat]);
    if (ring.length > 0) {
        const first = ring[0];
        const last = ring[ring.length - 1];
        if (first[0] !== last[0] || first[1] !== last[1]) ring.push([...first]);
    }
    return {
        type: 'Feature',
        properties: {
            hex_id: item.hex_id,
            height,
            label: item.name || item.terrain_name || item.terrain_code,
            // 通常時・管理画面と同じ地形色を残し、村選択中だけ別レイヤーで候補を示す。
            color: item.terrain_color || '#3b82f6',
            ...(selectingVillage && { choice: villageChoice(item).kind }),
        },
        geometry: { type: 'Polygon', coordinates: [ring] },
    };
}

// 取得範囲が同じでも所属村のレベルが変われば、精霊樹と同時に地形も更新する。
export function drawVillageCells(map: MapLibreMap, cells: RegisteredHex[], heights: ReadonlyMap<string, number>, selectingVillage = false) {
    const source = map.getSource<GeoJSONSource>(SOURCE_ID);
    if (!source) return;
    return source.setData({
        type: 'FeatureCollection',
        features: cells.map(cell => createPolygon(cell, heights.get(cell.hex_id) ?? 0, selectingVillage)),
    });
}

/** モード変更で取得先が変わっても、村の発光より先に地形レイヤーを用意して描画順を保つ。 */
export function addRegisteredHexLayers(map: MapLibreMap) {
    const empty: FeatureCollection<Polygon> = { type: 'FeatureCollection', features: [] };

    if (!map.getSource(SOURCE_ID)) {
        map.addSource(SOURCE_ID, { type: 'geojson', data: empty });
    }

    // h3Grid.ts の選択レイヤー名は 'hex-fill' 。必ずそれより下に置く。
    const beforeId = map.getLayer('hex-fill') ? 'hex-fill' : undefined;
    if (!map.getLayer(FILL_ID)) {
        map.addLayer({
            id: FILL_ID,
            type: 'fill',
            source: SOURCE_ID,
            filter: ['==', ['get', 'height'], 0],
            paint: {
                'fill-color': ['get', 'color'],
                'fill-opacity': 0.4,
            },
        }, beforeId);
    }
    // 0mのマスは従来の平面のまま。立体部分の下に同じ地形色を重ねない。
    if (!map.getLayer(RAISED_LAYER)) {
        map.addLayer({
            id: RAISED_LAYER, type: 'fill-extrusion', source: SOURCE_ID,
            filter: ['>', ['get', 'height'], 0],
            paint: {
                'fill-extrusion-color': ['get', 'color'],
                'fill-extrusion-height': ['get', 'height'],
                'fill-extrusion-opacity': 0.4,
            },
        }, beforeId);
    }
    if (!map.getLayer(BORDER_ID)) {
        map.addLayer({
            id: DESTINATION_LAYER, type: 'fill', source: SOURCE_ID,
            filter: ['==', ['get', 'hex_id'], ''],
            paint: { 'fill-color': '#ef767c', 'fill-opacity': 0.32 },
        }, beforeId);
        map.addLayer({
            id: BORDER_ID,
            type: 'line',
            source: SOURCE_ID,
            minzoom: VILLAGE_FLAG_MIN_ZOOM,
            paint: {
                'line-color': '#ffffff',
                'line-width': 1,
                // 地形色や所属村の強調は残し、村旗が見える最後の1段で白線だけを消す。
                // 引いたときは海上の格子を控えめにし、初期ズームでも地形が透ける濃さに留める。
                'line-opacity': ['interpolate', ['linear'], ['zoom'],
                    VILLAGE_FLAG_MIN_ZOOM, 0, BG_GRID_MIN_ZOOM, 0.55, MAP_ZOOM, 0.7],
            },
        }, beforeId);
    }
}

/**
 * map の load イベント後、addH3Layers(map) を呼んだ後に実行する。
 * 既存の選択マス (hex-fill) は消さず、登録済みマスをその下に追加する。
 * 初回と移動完了時に必要な範囲を取得し、返り値の関数で購読と通信を解除する。
 */
export function attachRegisteredHexLayer(
    map: MapLibreMap,
    onRegisteredHexes: (hexes: RegisteredHex[]) => void,
    onLoadError?: () => void,
    selectingVillage = false,
): () => void {
    let loadedBounds: Bounds | null = null;
    let pending: { bounds: Bounds; controller: AbortController } | null = null;
    // 管理画面から直接使う場合にも、同じ登録マスのレイヤーを作る。
    if (!map.getSource(SOURCE_ID)) addRegisteredHexLayers(map);
    // 確認画面では範囲取得と一緒に候補の光を止め、選んだ村の外周だけを強調する。
    const clearChoices = selectingVillage ? attachVillageChoices(map, SOURCE_ID) : undefined;

    async function refreshViewport(): Promise<void> {
        // 長距離の経路確認でのみ使う広域ズームでは、全域の村一覧を取得しない。
        if (map.getZoom() < MAP_MIN_ZOOM) return;
        const bounds = map.getBounds();
        const visible = {
            south: bounds.getSouth(), north: bounds.getNorth(),
            west: bounds.getWest(), east: bounds.getEast(),
        };
        // 中心座標が画面外にあってもH3の一部が見えるため、セル1個分の余白を確保する。
        const farthestLatitude = Math.max(Math.abs(visible.south), Math.abs(visible.north));
        const longitudeScale = Math.max(0.08, Math.cos(farthestLatitude * Math.PI / 180));
        // 初回選択では画面端の周辺マスから反対側まで最大2マス離れる。境界を含めて先に取得する。
        // 通常時も、画面に一部だけ見える周辺マスとその中心まで含めて村の外周を描く。
        const margin = CELL_MARGIN_DEGREES * (selectingVillage ? 3 : 2);
        const needed = expandBounds(visible, margin, margin / longitudeScale);

        if (loadedBounds && containsBounds(loadedBounds, needed)) {
            pending?.controller.abort();
            pending = null;
            return;
        }
        if (pending && containsBounds(pending.bounds, needed)) return;
        pending?.controller.abort();

        // 少し動くたびに通信しないよう、次の画面移動に備えて可視範囲の約20%ずつ先読みする。
        const requested = expandBounds(needed,
            (visible.north - visible.south) * PREFETCH_MARGIN_RATIO,
            (visible.east - visible.west) * PREFETCH_MARGIN_RATIO);
        const controller = new AbortController();
        pending = { bounds: requested, controller };
        try {
            // 通信中も取得済みのマスと地図を表示し、全画面スピナーを重ねない。
            // 保存版がない時だけ全項目を要求する。更新通知で旧版の進行中リクエストも破棄する。
            const atlas = await getTerrain();
            if (controller.signal.aborted) return;
            const bounds = apiBounds(requested);
            const { data: raw } = await axios.get<unknown>(API_URL, {
                params: { ...bounds, ...(selectingVillage && { selection: 1 }), ...(atlas && { layer: 'dynamic' }) },
                loadingScope: false,
                signal: controller.signal,
                headers: { Accept: 'application/json' },
            });
            if (controller.signal.aborted) return;
            if (atlas && !Array.isArray(raw)) {
                // 版全体で一意性とH3を検証済み。地形と村を一度の描画で入れ替える。
                const cells = combineTerrain(atlas, bounds, raw, selectingVillage);
                loadedBounds = requested;
                onRegisteredHexes(cells);
                return;
            }
            if (!Array.isArray(raw)) throw new Error('登録済みマスAPIは配列を返す必要があります');

            // 同一H3マスの重複排除。無効なH3は描画しない。
            const unique = new Map<string, RegisteredHex>();
            for (const item of raw) {
                if (isRegisteredHex(item) && isValidCell(item.hex_id)) {
                    unique.set(item.hex_id, item);
                }
            }
            if (controller.signal.aborted) return;
            // セルの地形色と精霊樹は同じ範囲の一覧で差し替える。
            loadedBounds = requested;
            onRegisteredHexes([...unique.values()]);
        } catch (error) {
            if (loadedBounds === requested) loadedBounds = null;
            if (!controller.signal.aborted) {
                // 出現マスの選択画面では、未登録の地域と通信失敗を見分けられるようにする。
                onLoadError?.();
                console.error('[WorldMap] 登録済みマスの取得・描画に失敗', error);
            }
        } finally {
            if (pending?.controller === controller) pending = null;
        }
    }

    function refreshVillages() {
        loadedBounds = null;
        pending?.controller.abort();
        pending = null;
        void refreshViewport();
    }
    const stopWatching = watchTerrain(refreshVillages);
    window.addEventListener(VILLAGE_STOCK_CHANGED, refreshVillages);
    window.addEventListener(VILLAGE_FLAG_CHANGED, refreshVillages);
    map.on('moveend', refreshViewport);
    void refreshViewport();
    return () => {
        stopWatching();
        window.removeEventListener(VILLAGE_STOCK_CHANGED, refreshVillages);
        window.removeEventListener(VILLAGE_FLAG_CHANGED, refreshVillages);
        map.off('moveend', refreshViewport);
        pending?.controller.abort();
        clearChoices?.();
    };
}
