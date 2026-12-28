import assert from 'node:assert/strict';
import test from 'node:test';
import {nextReaction, reactionBatch, reactions, reactionTarget} from '../resources/js/pages/world/components/panels/chatReactionState.ts';

// 同じ連番でも、通常発言と討伐のリアクションは別々の送信先へ渡す。
test('リアクションのまとめ読みと更新で同じ発言元を選ぶ', ()=>{
    assert.deepEqual(reactionBatch([1,-1,2,-9]), {chat:[1,2],boss:[1,9]});
    assert.deepEqual(reactionTarget(-1), {source:'boss',message_id:1});
    assert.deepEqual(reactionTarget(1), {source:'chat',message_id:1});
});

test('リアクションは一人1個で同じ種類なら取り消し、違う種類なら変更', ()=>{
    assert.equal(Object.keys(reactions).length,6);
    for (const kind of Object.keys(reactions)) {
        assert.equal(nextReaction(null,kind),kind);
        assert.equal(nextReaction(kind,kind),null);
    }
    assert.equal(nextReaction('like','leaf'),'leaf');
});
