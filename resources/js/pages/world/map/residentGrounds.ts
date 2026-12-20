import { cellToLatLng, isValidCell } from 'h3-js';
import type { FeatureCollection, Point, Polygon } from 'geojson';
import { cellRing } from './cellRing';

export type HuntingGround = { hex_id: string; mastered: boolean };
export const groundColors = { visited: '#087e8b', mastered: '#ef9916' } as const;

// 同じ狩場を近景では六角形、遠景では中心点で描く。極めた狩場も訪問総数には1か所として数える。
export function residentGrounds(grounds: HuntingGround[]) {
    const data: FeatureCollection<Polygon | Point, { mastered: boolean }> = { type: 'FeatureCollection', features: [] };
    let west = Infinity, east = -Infinity, north = -Infinity, south = Infinity;
    let visited = 0, mastered = 0;
    let origin: number | undefined;

    for (const { hex_id, mastered: complete } of grounds) {
        if (!isValidCell(hex_id)) continue;
        const [lat, lng] = cellToLatLng(hex_id);
        // 日付変更線を挟む隣同士のセルも同じ地図コピーの範囲で合わせる。
        origin ??= lng;
        const shift = 360 * Math.round((origin - lng) / 360);
        const ring = cellRing(hex_id)(1);
        for (const point of ring) {
            point[0] += shift;
            west = Math.min(west, point[0]);
            east = Math.max(east, point[0]);
            south = Math.min(south, point[1]);
            north = Math.max(north, point[1]);
        }

        visited++;
        if (complete) mastered++;
        const properties = { mastered: complete };
        data.features.push(
            { type: 'Feature', properties, geometry: { type: 'Polygon', coordinates: [ring] } },
            { type: 'Feature', properties, geometry: { type: 'Point', coordinates: [lng + shift, lat] } },
        );
    }

    const bounds: [number, number, number, number] = [west, south, east, north];
    return { data, bounds, visited, mastered };
}
