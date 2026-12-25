import { gridDistance, isValidCell } from 'h3-js';
import { readFileSync } from 'node:fs';

// 未登録の中間マスも距離に含める。離れ過ぎて座標を変換できない候補は範囲外。
const origin = process.argv[2];
const distances = Object.create(null);
for (const target of JSON.parse(readFileSync(0, 'utf8'))) {
    if (!isValidCell(origin) || !isValidCell(target)) continue;
    try { distances[target] = gridDistance(origin, target); }
    catch { distances[target] = Number.MAX_SAFE_INTEGER; }
}
process.stdout.write(JSON.stringify(distances));
