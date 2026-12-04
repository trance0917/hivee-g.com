import { MercatorCoordinate, Point, type Map } from 'maplibre-gl';

type ScreenArea = { left: number; top: number; right: number; bottom: number };

/** 傾いた地図で、パネルの外に経路全体が入る最大の倍率を選択時のズームを上限に求める。 */
export function travelRouteCamera(map: Map, route: MercatorCoordinate[], area: ScreenArea, selectedZoom: number) {
    const ground = (x: number, y: number) => {
        const p = MercatorCoordinate.fromLngLat(map.unproject([x, y]));
        return new Point(p.x, p.y);
    };
    // 画面の矩形を地面に戻すと、奥が広く手前が狭い台形になる。
    // 左上を原点、上辺・左辺を各1とする座標では、内部は 0 ≤ y ≤ 1、0 ≤ x ≤ 1 − taper × y。
    const farLeft = ground(area.left, area.top);
    const across = ground(area.right, area.top).sub(farLeft);
    const nearLeft = ground(area.left, area.bottom);
    const down = nearLeft.sub(farLeft);
    const nearWidth = ground(area.right, area.bottom).dist(nearLeft);
    const taper = Math.max(0, 1 - nearWidth / across.mag());
    const determinant = across.x * down.y - across.y * down.x;
    if (!Number.isFinite(determinant) || determinant === 0) return;

    const origin = route[0];
    let minX = 0, minY = 0, maxY = 0, maxRight = 0;
    for (const point of route) {
        const dx = point.x - origin.x, dy = point.y - origin.y;
        const x = (dx * down.y - dy * down.x) / determinant;
        const y = (across.x * dy - across.y * dx) / determinant;
        minX = Math.min(minX, x);
        minY = Math.min(minY, y);
        maxY = Math.max(maxY, y);
        maxRight = Math.max(maxRight, x + taper * y);
    }
    // 経路を最も広い奥側に寄せた場合の幅と高さから、平行移動だけで収まるか判定する。
    const extent = Math.max(maxY - minY, maxRight - minX - taper * minY);
    const zoom = Math.min(selectedZoom, map.getZoom() - Math.log2(extent));
    const scale = 2 ** (zoom - map.getZoom());

    // 収まる配置の中で中央に寄せる。横長の経路は手前の狭い部分にかからないようにする。
    const usableHeight = 1 - scale * (maxY - minY);
    const rightSlack = 1 - scale * (maxRight - minX - taper * minY);
    const yOffset = Math.min(usableHeight / 2, taper > 0 ? rightSlack / taper : Infinity);
    const y = -scale * minY + yOffset;
    const x = (1 - scale * (maxRight + minX) - taper * y) / 2;
    const target = farLeft.add(across.mult(x)).add(down.mult(y));
    const center = MercatorCoordinate.fromLngLat(map.getCenter());
    return {
        zoom,
        center: new MercatorCoordinate(origin.x + (center.x - target.x) / scale,
            origin.y + (center.y - target.y) / scale).toLngLat(),
    };
}
