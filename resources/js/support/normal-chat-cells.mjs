import { getResolution, gridDisk, isValidCell } from 'h3-js';

// 地図と同じH3で現在地を0マス目とし、村の登録状態にかかわらず5マス先まで含める。
const origin = process.argv[2];
const valid = /^[0-9a-f]{15}$/.test(origin ?? '') && isValidCell(origin) && getResolution(origin) === 8;
process.stdout.write(JSON.stringify(valid ? gridDisk(origin, 5) : null));
