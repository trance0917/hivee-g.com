import { strict as assert } from 'node:assert';
import { test } from 'node:test';
import { chapters, matchesTopic, topics } from '../resources/js/pages/world/components/guides/playGuide.ts';

// 小窓の「別タブで読む」から飛ぶ先が、ページ内に一つずつ存在すること。
test('遊び方の全項目をいずれか一つの章から開ける', () => {
    const ids = chapters.flatMap(chapter => chapter.ids);
    assert.deepEqual(ids.sort(), Object.keys(topics).sort());
    for (const id of ids) {
        assert.match(id, /^[a-z]+$/);
        assert.ok(topics[id].answer && topics[id].notes.length);
        assert.ok(matchesTopic(id, '  '));
    }
});

// 画面上のラベルや、プレイヤーが使いそうな呼び名でも見つけられる。
test('遊び方を見出し、説明、別名、全角の検索語から探せる', () => {
    assert.ok(matchesTopic('storage', 'カバン　満杯'));
    assert.ok(matchesTopic('travel', '駐屯 遠征'));
    assert.ok(matchesTopic('offering', '奉納を確定'));
    assert.ok(matchesTopic('gps', 'ｇｐｓ 再測位'));
    assert.ok(matchesTopic('supplies', '鈴 花蜜'));
    assert.ok(matchesTopic('results', '収穫結果'));
    assert.ok(matchesTopic('terrain', 'ボーナス 祝福'));
    assert.equal(matchesTopic('terrain', '祝福 バッグ'), false);
    assert.ok(Object.keys(topics).every(id => !matchesTopic(id, '.*')));
});
