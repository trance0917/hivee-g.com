import { MercatorCoordinate, type Map as WorldMap } from 'maplibre-gl';

/** 画面に正対する目印にも、精霊樹と同じ投影行列を使う。1回の地図更新で行列を共有する。 */
export function villageProjector(map: WorldMap) {
    let matrix: ArrayLike<number> | undefined;
    return (position: [number, number], height: number) => {
        if (!height) return map.project(position);
        const {x, y, z} = MercatorCoordinate.fromLngLat(position, height);
        // MapLibre 6 の map.project は標高を受け取らないため、カメラへの依存をここに限定する。
        const transform = map._camera.transform;
        const m = matrix ??= transform.getProjectionDataForCustomLayer(false).mainMatrix;
        const w = m[3] * x + m[7] * y + m[11] * z + m[15];
        return {
            x: (1 + (m[0] * x + m[4] * y + m[8] * z + m[12]) / w) * transform.width / 2,
            y: (1 - (m[1] * x + m[5] * y + m[9] * z + m[13]) / w) * transform.height / 2,
        };
    };
}
