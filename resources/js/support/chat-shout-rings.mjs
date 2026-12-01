import { getResolution, gridDiskDistances, isValidCell } from 'h3-js';

// 送信範囲と履歴の両方を、地図と同じH3ライブラリで計算する。
const [origin, steps] = process.argv.slice(2);
const valid = /^[0-9a-f]{15}$/.test(origin ?? '') && isValidCell(origin) && getResolution(origin) === 8;
process.stdout.write(JSON.stringify(valid ? gridDiskDistances(origin, Number(steps)) : null));
