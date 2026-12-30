import { cellArea, cellToLatLng, isValidCell } from 'h3-js';
import { MercatorCoordinate, type ExpressionSpecification, type Map } from 'maplibre-gl';
import type { Feature, FeatureCollection, LineString, Point } from 'geojson';
import { MAP_MAX_ZOOM } from './config';
import { travelRouteCamera } from './travelRouteCamera';

const ROUTE_PINK = '#ef83b2';
const PULSE_HALF_MS = 1600;

// MapLibreの円の半径はピクセル指定。ズームが1段上がるごとにマスと同じく直径を2倍にする。
function dotRadius(fraction: number, base: number | ExpressionSpecification = ['get', 'radiusAtZoomZero']): ExpressionSpecification {
    return ['interpolate', ['exponential', 2], ['zoom'],
        0, ['*', base, fraction],
        MAP_MAX_ZOOM, ['*', base, fraction * 2 ** MAP_MAX_ZOOM]];
}

// 芯は各マスの大きさを保つ。外光だけは出発マスを基準にして、半径と濃さの補間をMapLibreに任せる。
function animateRouteOrbs(map: Map, baseRadius: number, haloId: string) {
    const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
    let timer: number | undefined;

    function sync() {
        window.clearInterval(timer);
        if (!map.getLayer(haloId)) return;
        const animate = !motion.matches && !document.hidden;
        const transition = { duration: animate ? PULSE_HALF_MS : 0, delay: 0 };
        map.setPaintProperty(haloId, 'circle-radius-transition', transition);
        map.setPaintProperty(haloId, 'circle-opacity-transition', transition);
        if (!animate) {
            map.setPaintProperty(haloId, 'circle-radius', dotRadius(1.1, baseRadius));
            map.setPaintProperty(haloId, 'circle-opacity', 0.66);
            return;
        }

        let expanding = true;
        function breathe() {
            map.setPaintProperty(haloId, 'circle-radius', dotRadius(expanding ? 1.65 : 1.04, baseRadius));
            map.setPaintProperty(haloId, 'circle-opacity', expanding ? 0.76 : 0.32);
            expanding = !expanding;
        }
        breathe();
        timer = window.setInterval(breathe, PULSE_HALF_MS);
    }
    motion.addEventListener('change', sync);
    document.addEventListener('visibilitychange', sync);
    sync();
    return () => {
        window.clearInterval(timer);
        motion.removeEventListener('change', sync);
        document.removeEventListener('visibilitychange', sync);
    };
}

/** 出発確認中だけ、サーバーが見積もった経路を地図に重ねる。 */
export function showTravelRoute(map: Map, path: string[], dialog: HTMLDialogElement | null, leg?: 'outbound' | 'returning') {
    const harvest = leg !== undefined;
    const SOURCE = harvest ? 'harvest-route-preview' : 'travel-route-preview';
    const LINE = SOURCE + '-line';
    const HALO = SOURCE + '-halo';
    const DOT = SOURCE + '-dot';
    const color = leg === 'returning' ? '#3980d8' : harvest ? '#d74146' : ROUTE_PINK;
    if (path.length < (harvest ? 1 : 2) || !path.every(isValidCell)) return;
    const original = {
        center: map.getCenter(), zoom: map.getZoom(), pitch: map.getPitch(),
        bearing: map.getBearing(), padding: map.getPadding(),
    };
    const minZoom = map.getMinZoom();
    let previousLng = original.center.lng;
    const coordinates = path.map(hex => {
        const [lat, lng] = cellToLatLng(hex);
        // 日付変更線をまたぐ経路も、隣り合うマスを同じ地図コピーに置く。
        previousLng = lng + 360 * Math.round((previousLng - lng) / 360);
        const point: [number, number] = [previousLng, lat];
        return point;
    });
    const groundRoute = coordinates.map(point => MercatorCoordinate.fromLngLat(point));
    const dots = coordinates.map((point, i): Feature<Point, { radiusAtZoomZero: number; goal: boolean }> => {
        // 各マスと等面積の円を基準に、直径が17.6%の光を置く。ズーム0の世界幅は512px。
        const radiusMeters = Math.sqrt(cellArea(path[i], 'm2') / Math.PI) * 0.176;
        return {
            type: 'Feature', geometry: { type: 'Point', coordinates: point },
            properties: { goal: harvest && i === path.length - 1, radiusAtZoomZero: 512 * groundRoute[i].meterInMercatorCoordinateUnits() * radiusMeters },
        };
    });
    const data: FeatureCollection<LineString | Point> = {
        type: 'FeatureCollection',
        features: [...dots],
    };
    if (coordinates.length > 1) data.features.unshift({ type: 'Feature', geometry: { type: 'LineString', coordinates }, properties: {} });
    // 線と点は同じセル中心を使い、縮小時も迂回した角を省略しない。
    map.addSource(SOURCE, { type: 'geojson', data, tolerance: 0 });
    map.addLayer({
        id: LINE, type: 'line', source: SOURCE, filter: ['==', ['geometry-type'], 'LineString'],
        layout: { 'line-cap': 'round', 'line-join': 'round' },
        paint: {
            'line-color': color, 'line-opacity': 0.68, 'line-blur': 1.3,
            'line-width': ['interpolate', ['linear'], ['zoom'], 8, 3, MAP_MAX_ZOOM, 5],
        },
    });
    // 線の上に外周の光と丸い芯を重ね、出発地から目的地まで同じ色でつなぐ。
    const haloRadius = dots[0].properties.radiusAtZoomZero;
    map.addLayer({
        id: HALO, type: 'circle', source: SOURCE, filter: ['==', ['geometry-type'], 'Point'],
        paint: {
            'circle-pitch-alignment': 'map', 'circle-radius': dotRadius(1.1, haloRadius),
            'circle-color': color, 'circle-blur': 0.75, 'circle-opacity': 0.66,
        },
    });
    map.addLayer({
        id: DOT, type: 'circle', source: SOURCE, filter: ['==', ['geometry-type'], 'Point'],
        paint: {
            'circle-pitch-alignment': 'map', 'circle-radius': dotRadius(0.89),
            'circle-stroke-width': ['case', ['==', ['get', 'goal'], true], 2, 0], 'circle-stroke-color': leg === 'returning' ? '#224f94' : '#8c232c',
            'circle-color': color, 'circle-blur': 0.23, 'circle-opacity': 0.94,
        },
    });

    const stopOrbs = animateRouteOrbs(map, haloRadius, HALO);
    const container = map.getContainer();
    function fitRoute() {
        const view = container.getBoundingClientRect();
        const panel = dialog?.getBoundingClientRect();
        if (!view.width || !view.height || (panel && !panel.width)) return;
        const freeLeft = panel ? Math.max(0, panel.left - view.left) : view.width;
        const freeAbove = panel ? Math.max(0, panel.top - view.top) : view.height;
        const useLeft = freeLeft * view.height > freeAbove * view.width;
        const gap = Math.min(36, (useLeft ? freeLeft : freeAbove) / 6, view.height / 6, view.width / 6);
        const area = {
            top: gap, left: gap,
            right: (useLeft ? freeLeft : view.width) - gap,
            bottom: (useLeft ? view.height : freeAbove) - gap,
        };
        if (area.right <= area.left || area.bottom <= area.top) return;
        if (!panel && coordinates.every(point => {
            const { x, y } = map.project(point);
            return x >= gap && x <= area.right && y >= gap && y <= area.bottom;
        })) return;
        const camera = travelRouteCamera(map, groundRoute, area, original.zoom);
        if (camera) map.easeTo({ ...camera, duration: 350 });
    }

    // 長距離でも経路を収められるよう、確認中だけ通常操作のズーム下限を外す。
    if (dialog) map.setMinZoom(0);
    const observer = new ResizeObserver(fitRoute);
    observer.observe(container);
    if (dialog) observer.observe(dialog);
    return () => {
        stopOrbs();
        observer.disconnect();
        if (!map.getLayer(DOT)) return; // ワールドから離脱し、地図自体が破棄された場合。
        map.removeLayer(DOT);
        map.removeLayer(HALO);
        map.removeLayer(LINE);
        map.removeSource(SOURCE);
        if (dialog) {
            map.jumpTo(original);
            map.setMinZoom(minZoom);
        }
    };
}
