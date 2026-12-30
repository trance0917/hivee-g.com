import { readFileSync } from 'node:fs';
import { latLngToCell } from 'h3-js';

// 位置情報は標準入力からだけ取得し、ワールドと同じ解像度のセルIDだけを返す。
try {
    const [latitude, longitude] = JSON.parse(readFileSync(0, 'utf8'));
    if (!Number.isFinite(latitude) || Math.abs(latitude) > 90 || !Number.isFinite(longitude) || Math.abs(longitude) > 180) {
        process.exitCode = 1;
    } else {
        process.stdout.write(latLngToCell(latitude, longitude, 8));
    }
} catch {
    // JSONの解析例外には入力値が含まれ得るため、標準エラーにも出力しない。
    process.exitCode = 1;
}
