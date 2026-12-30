import * as maplibregl from 'maplibre-gl';
import workerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?worker&url';
import { cellToLatLng, isValidCell, latLngToCell } from 'h3-js';
import { cellRing } from '@/pages/world/map/cellRing';
import { H3_RESOLUTION, MAP_CENTER, MAP_MAX_ZOOM, MAP_STYLE_URL } from '@/pages/world/map/config';
import { attachRegisteredHexLayer, drawVillageCells, type RegisteredHex } from '@/pages/world/map/registeredHexLayer';

export type MapCell = Pick<RegisteredHex, 'hex_id' | 'name' | 'terrain_name'> & {
    latitude: number | string;
    longitude: number | string;
};

const coordinates = (cell: MapCell): [number, number] => [Number(cell.longitude), Number(cell.latitude)];

// 検索一覧から開いた村も、地図で選び直した村も同じ六角形の中心を使う。
export function cellFromHex({hex_id, name, terrain_name}: Pick<MapCell, 'hex_id' | 'name' | 'terrain_name'>): MapCell | null {
    if (!isValidCell(hex_id)) return null;
    const [latitude, longitude] = cellToLatLng(hex_id);
    return {hex_id, name, terrain_name, latitude, longitude};
}

// ボスの出現予約と村独自ドロップで、登録済みのマスを選ぶ地図を共用する。
export function mountCellMap(
    container: HTMLElement,
    center: MapCell | null,
    choose: (cell: MapCell | null) => void,
    inform: (message: string) => void,
    // 宝箱では複数の候補を同時に強調する。通常の村選びは従来どおり1マス。
    candidates?: Set<string>,
) {
    maplibregl.setWorkerUrl(workerUrl);
    const map = new maplibregl.Map({
        container, style: MAP_STYLE_URL, center: center ? coordinates(center) : MAP_CENTER,
        zoom: 12, minZoom: 10, maxZoom: MAP_MAX_ZOOM, doubleClickZoom: false, dragRotate: false, touchPitch: false,
    });
    map.addControl(new maplibregl.NavigationControl({showCompass:false}), 'top-right');
    let cells = new Map<string, RegisteredHex>();
    let selected: MapCell | null = null;
    let detach: (() => void) | undefined;
    let fallback = false;

    function highlight(cell: MapCell | null) {
        selected = cell;
        const source = map.getSource<maplibregl.GeoJSONSource>('boss-location');
        if (!source) return;
        source.setData({
            type: 'FeatureCollection',
            features: (candidates ? [...candidates] : cell ? [cell.hex_id] : []).filter(isValidCell).map(id => ({
                type: 'Feature', properties: {},
                geometry: {type: 'Polygon', coordinates: [cellRing(id)(1)]},
            })),
        });
    }

    // 背景地図の取得に失敗しても登録済みのマスは地形色で描画する。
    map.on('error', () => {
        if (detach || fallback || map.isStyleLoaded()) return;
        fallback = true;
        map.setStyle({version: 8, sources: {}, layers: []});
    });
    map.once('load', () => {
        // ワールドと同じ表示範囲の取得・キャンセル処理を使い、全国の村を一括取得しない。
        detach = attachRegisteredHexLayer(map, rows => {
            cells = new Map(rows.map(row => [row.hex_id, row]));
            drawVillageCells(map, rows, new Map());
            inform(rows.length ? '色の付いたマスをタップして選択してください。' : 'この周辺に登録済みのマスはありません。');
        }, () => inform('マスを取得できませんでした。地図を動かして再試行してください。'));
        map.addSource('boss-location', {type:'geojson', data:{type:'FeatureCollection', features:[]}});
        map.addLayer({id:'boss-fill', type:'fill', source:'boss-location', paint:{'fill-color':'#f89b26','fill-opacity':0.52}});
        map.addLayer({id:'boss-line', type:'line', source:'boss-location', paint:{'line-color':'#a94005','line-width':3}});
        highlight(selected);
    });
    map.on('click', event => {
        const id = latLngToCell(event.lngLat.lat, event.lngLat.lng, H3_RESOLUTION);
        const cell = cells.get(id);
        if (!cell) {
            choose(null);
            inform('色の付いた登録済みのマスを選んでください。');
            return;
        }
        // 上限でも登録済みの候補は外せるようにする。
        if (candidates && candidates.size >= 500 && !candidates.has(id)) {
            inform('候補は500マスまでです。ほかの候補を外してから追加してください。');
            return;
        }
        choose(cellFromHex(cell));
        inform(candidates
            ? (candidates.has(id) ? '候補に追加しました。' : '候補から外しました。')
            : '選択したマスを確認してください。');
    });
    return {
        highlight,
        centerOn(cell: MapCell) {
            map.jumpTo({center: coordinates(cell), zoom: 13});
        },
        remove() {
            detach?.();
            map.remove();
        },
    };
}
