import assert from 'node:assert/strict';
import test from 'node:test';
import {chatViewport, combatCountdown} from '../resources/js/pages/world/components/panels/chatHudMetrics.ts';

test('キーボードが地図に重なる場合も、地図ごと縮む場合も送信欄は可視範囲内', ()=>{
    // 地図の下端から持ち上げた送信欄は、スクロールした場合にもキーボードの上に収まる。
    for (const [bottom, top, height, expected] of [
        [844, 0, 844, 0], [844, 0, 454, 390], [844, 97, 454, 293],
        [454, 0, 454, 0], [390, 48, 147, 195], [380, 0, 413, 0],
    ]) {
        const bounds = chatViewport(bottom, top, height);
        assert.equal(bounds.inset, expected);
        assert.ok(bottom - bounds.inset <= top + height);
        assert.ok(bounds.height <= height);
    }
});

test('討伐のカウントダウンは残り1秒未満、端末復帰、開始時刻ちょうどで負数を表示しない', ()=>{
    const next = 5000000;
    assert.equal(combatCountdown(next, next-3610000), '次の戦闘まで 01:00:10');
    assert.equal(combatCountdown(next, next-59999), '次の戦闘まで 01:00');
    assert.equal(combatCountdown(next, next-1), '次の戦闘まで 00:01');
    assert.equal(combatCountdown(next, next), '戦闘結果を集計中');
    assert.equal(combatCountdown(next, next+15000), '戦闘結果を集計中');
});
