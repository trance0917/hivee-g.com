import assert from 'node:assert/strict';
import test from 'node:test';
import { getChatCell } from '../resources/js/pages/world/components/panels/chatLocation.ts';
import { CHAT_MESSAGE_LIMIT, chatComposerReducer as reduce, chatMessageLength, draftKey, initialComposer, makeChatPayload } from '../resources/js/pages/world/components/panels/chatComposer.ts';

const alice = { id: 1, name: 'はち', text_id: 'alice' };
const bob = { id: 2, name: 'はち', text_id: 'bob' };

test('本文の先頭記号と絵文字を100文字の上限に含める', () => {
    const message = '*#@ ' + '🌸'.repeat(96);
    assert.equal(chatMessageLength(' ' + message + ' '), CHAT_MESSAGE_LIMIT);
    assert.equal(chatMessageLength(message + '🌸'), CHAT_MESSAGE_LIMIT + 1);
});

test('村が初期値で、記号を含む本文も選んだ送り先にだけ送る', () => {
    const village = reduce(initialComposer, { type: 'edit', text: ' ** 本文 ' });
    // 旧端末で開いた村が未確定なら送らず、メンションは本文や個人の宛先と分ける。
    assert.equal(makeChatPayload(village), null);
    assert.deepEqual(makeChatPayload({...village,roomId:12}), { type: 'village', village_id:12, message: '** 本文' });
    assert.deepEqual(makeChatPayload({...village,roomId:12,mentionId:2}),
        {type:'village',village_id:12,mention_user_id:2,message:'** 本文'});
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

test('通常の下書きを全体に誤送信せず、送り先を戻すと復元できる', () => {
    // 近くの人への発言を全体の下書きに引き継がない。
    const normal = reduce(initialComposer, { type: 'select', destination: 'normal' });
    const edited = reduce(normal, { type: 'edit', text: '近くの皆さんへ' });
    const global = reduce(edited, { type: 'select', destination: 'global' });
    assert.equal(makeChatPayload(global), null);
    const back = reduce(global, { type: 'select', destination: 'normal' });
    assert.deepEqual(makeChatPayload(back), { type: 'normal', message: '近くの皆さんへ' });
});

test('現在地を解像度8のセルに変換し、短時間だけブラウザの測位結果を再利用する', async () => {
    const geolocation = {
        getCurrentPosition(success, _error, options) {
            assert.equal(options.maximumAge, 30_000);
            success({ coords: { latitude: 34.699549, longitude: 135.486715 } });
        },
    };
    assert.equal(await getChatCell(8, geolocation), '882e6105edfffff');
});

test('位置情報の許可拒否や取得タイムアウトを通知する', async () => {
    const rejectPosition = (code) => ({
        getCurrentPosition(_success, failure) { failure({ code }); },
    });
    await assert.rejects(getChatCell(8, rejectPosition(1)), /許可が必要/);
    await assert.rejects(getChatCell(8, rejectPosition(3)), /取得できませんでした/);
});
