import assert from 'node:assert/strict';
import test from 'node:test';
import {addBossAppearance, latestBossAppearance, latestChatMessage, replaceChatHistory, tabTimeline} from '../resources/js/pages/world/components/panels/chatMessages.ts';

// 出現案内は専用チャットの会話でもDMでもない。送信先を増やさず、一時行として扱う。
test('出現案内は履歴の更新・タブの切替・同じ開催の再送で重複しない', () => {
    const pin = {id: 5, name: '衣蛸', place: '沖縄県 深海', hex: 'away', lat: 26, lng: 127};
    const rows = addBossAppearance([], pin);
    assert.equal(addBossAppearance(rows, pin), rows);
    const history = replaceChatHistory(rows, 'direct', [{type: 4, id: 12}], new Set());
    assert.equal(latestBossAppearance(history), pin);
    assert.equal(latestChatMessage(history).id, 12);
    assert.deepEqual(tabTimeline(history, 'village'), rows);
    assert.equal(latestBossAppearance([...history, {kind: 'message', message: {type: 3, id: 13}}]), undefined);
    assert.equal(addBossAppearance(history, {...pin, id: 6}).length, 3);
});
