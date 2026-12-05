import { cellToLatLng, latLngToCell } from 'h3-js';
import type { SpiritTreeGrowth } from '../pages/world/map/spiritTreeGrowth';

export function createTreeSamples(growth: SpiritTreeGrowth, resolution: number) {
    return growth.map(variant => {
        // 大阪市の梅田〜天王寺付近に、1行2段階、各段階は西から小→大の順で配置する。
        const index = variant.stage - 1;
        const latitude = 34.707 - Math.floor(index / 2) * 0.013;
        const longitude = 135.486 + ((index % 2) * 3 + variant.column) * 0.014;
        const hexId = latLngToCell(latitude, longitude, resolution);
        const [lat, lng] = cellToLatLng(hexId);
        return { ...variant, hexId, center: [lng, lat] as [number, number] };
    });
}
