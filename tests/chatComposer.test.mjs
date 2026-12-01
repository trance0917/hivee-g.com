import assert from 'node:assert/strict';
import test from 'node:test';
import { chatComposerReducer as reduce, draftKey, initialComposer, makeChatPayload } from '../resources/js/pages/world/components/panels/chatComposer.ts';

const alice = { id: 1, name: 'はち', text_id: 'alice' };
const bob = { id: 2, name: 'はち', text_id: 'bob' };

test('村が初期値で、記号を含む本文も選んだ送り先にだけ送る', () => {
    const village = reduce(initialComposer, { type: 'edit', text: ' ** 本文 ' });
    assert.deepEqual(makeChatPayload(village), { type: 'village', message: '** 本文' });
    const global = reduce(village, { type: 'select', destination: 'global' });
    assert.equal(makeChatPayload(global), null);
    assert.deepEqual(makeChatPayload(reduce(global, { type: 'edit', text: '@alice 本文' })),
        { type: 'global', message: '@alice 本文' });
});

test('個人宛の下書きは相手ごとに復元し、送信成功時は該当分だけ消す', () => {
    let state = reduce(initialComposer, { type: 'select', destination: 'direct' });
    assert.equal(makeChatPayload(state), null);
    state = reduce(state, { type: 'address', recipient: alice });
    state = reduce(state, { type: 'edit', text: '一人目の私信' });
    const sent = draftKey(state);
    state = reduce(state, { type: 'select', destination: 'global' });
    assert.equal(makeChatPayload(state), null);
    state = reduce(state, { type: 'select', destination: 'direct' });
    assert.deepEqual(makeChatPayload(state), { type: 'direct', message: '一人目の私信',
        recipient_user_id: 1, recipient_text_id: 'alice' });
    state = reduce(state, { type: 'address', recipient: bob });
    assert.equal(makeChatPayload(state), null);
    state = reduce(state, { type: 'edit', text: '二人目の私信' });
    state = reduce(state, { type: 'clear', key: sent });
    assert.equal(makeChatPayload(state).message, '二人目の私信');
    assert.equal(makeChatPayload(reduce(state, { type: 'address', recipient: alice })), null);
    assert.equal(makeChatPayload(reduce(state, { type: 'address', recipient: null })), null);
});
