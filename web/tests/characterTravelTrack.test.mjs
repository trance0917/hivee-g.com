import assert from 'node:assert/strict';
import test from 'node:test';
import { makeTravelTrack, sampleTravelTrack as sampleWithHeight } from '../resources/js/pages/world/map/characterTravelTrack.ts';

// 平地のケースにも、実際の描画と同じように標高表を渡す。
const sampleTravelTrack = (track, time) => sampleWithHeight(track, time, new Map());
const point = (x, y) => ({ x, y, meter: 1 });
const close = (actual, expected) => assert.ok(Math.abs(actual - expected) < 1e-9);

test('マスごとの短縮で20秒と80秒に分かれた道を進み、途中帰還でも位置が飛ばない', () => {
    // 60秒時点で2区間目の半分。帰還開始時も同じ地点から折り返す。
    const points = [point(0.2, 0.2), point(0.4, 0.2), point(0.6, 0.2)];
    const out = makeTravelTrack(points, 0, 100000, undefined, [0.2, 1]);
    const back = makeTravelTrack(points, 60000, 120000, 0.6, [0.2, 1]);
    close(sampleTravelTrack(out, 20000).x, 0.4);
    close(sampleTravelTrack(out, 60000).x, 0.5);
    close(sampleTravelTrack(back, 60000).x, 0.5);
    close(sampleTravelTrack(back, 120000).x, 0.2);
    close(sampleTravelTrack(out, 100000).x, 0.6);
});

test('長さの違う2区間を等時間で進み、曲がり角で向きが変わる', () => {
    const track = makeTravelTrack([point(0.2, 0.2), point(0.4, 0.2), point(0.4, 0.3)], 1000, 5000);
    const east = sampleTravelTrack(track, 2000);
    close(east.x, 0.3);
    close(east.y, 0.2);
    close(east.heading, Math.PI / 2);
    const corner = sampleTravelTrack(track, 3000);
    close(corner.x, 0.4);
    close(corner.y, 0.2);
    const turning = sampleTravelTrack(track, 3180);
    close(turning.heading, Math.PI / 4);
    const south = sampleTravelTrack(track, 4000);
    close(south.x, 0.4);
    close(south.y, 0.25);
    close(south.heading, 0);
    const arrived = sampleTravelTrack(track, 7000);
    close(arrived.y, 0.3);
    assert.equal(arrived.moving, false);
});

test('日付変更線の隣接マスへは短い側を通る', () => {
    const track = makeTravelTrack([point(0.999, 0.5), point(0.001, 0.5)], 1000, 2000);
    close(sampleTravelTrack(track, 1500).x, 1);
    close(sampleTravelTrack(track, 1500).heading, Math.PI / 2);
});

test('討伐地への途中で引き返すと、同じ座標と高さから反対を向いて駐屯地まで戻る', () => {
    const points = [point(0.2, 0.2), point(0.4, 0.2), point(0.4, 0.3)].map((p, hex) => ({...p,hex}));
    const heights = new Map([[1,100],[2,250]]);
    const out = makeTravelTrack(points, 1000, 5000);
    const back = makeTravelTrack(points, 4000, 7000, 0.75);
    const a = sampleWithHeight(out, 4000, heights), b = sampleWithHeight(back, 4000, heights);
    close(a.x,b.x);
    close(a.y,b.y);
    close(a.height,b.height);
    close(b.heading - a.heading,Math.PI);
    close(sampleWithHeight(back, 5000, heights).y,0.2);
    const home = sampleWithHeight(back, 7000, heights);
    close(home.x,0.2);
    close(home.y,0.2);
    assert.equal(home.moving,false);
});
