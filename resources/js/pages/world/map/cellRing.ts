import { cellToBoundary, cellToLatLng } from 'h3-js';

/** 同じセルを異なる半径で描く。日付変更線では各頂点を中心と同じ地図コピーに置く。 */
export function cellRing(hexId: string) {
    const [lat, lng] = cellToLatLng(hexId);
    const boundary = cellToBoundary(hexId, true);
    return (scale: number) => {
        const ring = boundary.map(([x, y]) => {
            const deltaLng = x - lng;
            return [lng + (deltaLng - 360 * Math.round(deltaLng / 360)) * scale, lat + (y - lat) * scale];
        });
        const first = ring[0];
        const last = ring[ring.length - 1];
        if (first[0] !== last[0] || first[1] !== last[1]) ring.push(first);
        return ring;
    };
}
