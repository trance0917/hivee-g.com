import type { Map } from 'maplibre-gl';
import { cellRing } from './cellRing';
import { MAP_MAX_ZOOM } from './config';

export type GpsFix = { point: [number, number]; accuracy: number };
export type GpsOverlay = { space: HTMLElement; dot: HTMLElement; outline: SVGPolygonElement };

/** 測位点は端末の経緯度、青枠はサーバーが確定したH3境界。どちらもワールドの選択状態に書き込まない。 */
export function startGpsView(map: Map, { space, dot, outline }: GpsOverlay) {
    const original = { center: map.getCenter(), zoom: map.getZoom(), pitch: map.getPitch(), bearing: map.getBearing() };
    let point: GpsFix['point'] | null = null;
    let ring: number[][] = [];

    // マーカーはダイアログの透明部分に投影し、村旗や3Dモデルに重なっても見失わないようにする。
    function draw() {
        if (!point) return;
        const p = map.project(point);
        dot.style.transform = `translate3d(${p.x}px,${p.y}px,0)`;
        outline.setAttribute('points', ring.map(([lng, lat]) => {
            const projected = map.project([lng, lat]);
            return projected.x + ',' + projected.y;
        }).join(' '));
    }

    function frame(duration: number) {
        if (!point || !space.clientHeight) return;
        const [lng, lat] = point;
        // 端に立っていても六角形全体が収まるよう、測位点を中心に最遠の頂点までの余白を両側に取る。
        const dx = Math.max(0.0001, ...ring.map(p => Math.abs(p[0] - lng)));
        const dy = Math.max(0.0001, ...ring.map(p => Math.abs(p[1] - lat)));
        const bottom = Math.max(0, map.getContainer().clientHeight - space.clientHeight);
        const camera = map.cameraForBounds([[lng - dx, lat - dy], [lng + dx, lat + dy]], {
            bearing: 0, padding: { top: 24, right: 22, left: 22, bottom: bottom + 24 }, maxZoom: MAP_MAX_ZOOM,
        });
        map.easeTo({ center: point, zoom: camera?.zoom ?? MAP_MAX_ZOOM, bearing: 0, pitch: 0,
            offset: [0, -bottom / 2], duration });
        draw();
    }

    // 画面回転や倉庫警告で下部の操作欄の高さが変わった場合も現在地を隠さない。
    const resize = new ResizeObserver(() => { if (!map.isMoving()) frame(0); });
    resize.observe(space);
    map.on('move', draw);
    return {
        focus(fix: GpsFix, hex?: string) {
            point = fix.point;
            ring = hex ? cellRing(hex)(1) : [];
            frame(550);
        },
        close() {
            resize.disconnect();
            map.off('move', draw);
            // GPS表示用の視点を次の画面や別アカウントに残さない。
            if (point && map.getContainer().isConnected) map.jumpTo(original);
        },
    };
}
