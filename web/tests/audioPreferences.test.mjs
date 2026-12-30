import assert from 'node:assert/strict';
import test from 'node:test';
import axios from 'axios';
import { createAudioSession } from '../resources/js/audio/audioPreferences.ts';
import { installSoundEffects, playSoundEffect } from '../resources/js/audio/soundEffects.ts';

const off = { bgm: false, effects: false };
const music = { bgm: true, effects: false };
const effects = { bgm: false, effects: true };
const both = { bgm: true, effects: true };

// アカウントごとに設定を読み直し、ワールド再訪時の初期値も確認する。
test('ゲスト・未選択・形式不正なら両方無音。保存済みなら両方OFFも回答済み', () => {
    for (const [owner, data] of [[undefined, both], [1, null], [1, undefined], [1, { bgm: 'true', effects: true }]]) {
        const state = createAudioSession(owner, data).getState();
        assert.equal(state.chosen, false);
        assert.deepEqual(state.enabled, off);
    }
    for (const data of [off, music, effects, both]) {
        const state = createAudioSession(2, data).getState();
        assert.equal(state.chosen, true);
        assert.deepEqual(state.enabled, data);
    }
});

test('初回は保存完了まで無音で、連打しても1回だけ。後から片方ずつ変更できる', async t => {
    const put = t.mock.method(axios, 'put', async (path, body) => ({
        data: { user_id: body.expected_user_id, audio_preferences: { bgm: body.bgm, effects: body.effects } },
    }));
    const session = createAudioSession(8, null);
    const first = session.getState().save(music);
    void session.getState().save(both);
    assert.deepEqual(session.getState().enabled, off);
    assert.equal(session.getState().chosen, false);
    await first;
    assert.equal(put.mock.callCount(), 1);
    assert.deepEqual(put.mock.calls[0].arguments.slice(0, 2), [
        '/api/world/settings/audio', { expected_user_id: 8, initial: true, ...music },
    ]);
    assert.equal(session.getState().chosen, true);
    assert.deepEqual(session.getState().enabled, music);
    await session.getState().save(both);
    assert.equal(put.mock.calls[1].arguments[1].initial, false);
    assert.deepEqual(session.getState().enabled, both);
    const mute = session.getState().save(effects);
    assert.deepEqual(session.getState().enabled, effects);
    await mute;
    assert.deepEqual(session.getState().enabled, effects);
});

test('保存に失敗してもOFFは維持し、未保存のONは反映しない', async t => {
    t.mock.method(axios, 'put', async () => { throw new Error('offline'); });
    const session = createAudioSession(8, music);
    await session.getState().save(effects);
    assert.deepEqual(session.getState().enabled, off);
    assert.deepEqual(session.getState().retry, effects);
    assert.equal(session.getState().saving, false);
    const first = createAudioSession(9, null);
    await first.getState().save(both);
    assert.equal(first.getState().chosen, false);
    assert.deepEqual(first.getState().enabled, off);
});

test('別人の応答・選択と違う応答・別端末の初回確定からは再生を開始しない', async t => {
    const put = t.mock.method(axios, 'put', async () => ({ data: { user_id: 2, audio_preferences: both } }));
    const session = createAudioSession(1, null);
    await session.getState().save(both);
    assert.equal(session.getState().chosen, false);
    put.mock.mockImplementation(async () => ({ data: { user_id: 1, audio_preferences: both } }));
    await session.getState().save(off);
    assert.equal(session.getState().chosen, false);
    put.mock.mockImplementation(async () => { throw { isAxiosError: true, response: { status: 409 } }; });
    await session.getState().save(off);
    assert.equal(session.getState().chosen, false);
    assert.deepEqual(session.getState().enabled, off);
    assert.match(session.getState().error, /再読み込み/);
});

test('地図の効果音はON期間だけ再生し、OFF後に読み込みが完了しても鳴らさない', async t => {
    const original = { document: globalThis.document, AudioContext: globalThis.AudioContext };
    t.after(() => {
        for (const [key, value] of Object.entries(original)) {
            if (value === undefined) delete globalThis[key];
            else globalThis[key] = value;
        }
    });
    let starts = 0, closes = 0;
    globalThis.document = new EventTarget();
    globalThis.AudioContext = class {
        state = 'running';
        async decodeAudioData() { return {}; }
        createBufferSource() { return { connect() {}, start() { starts++; } }; }
        async close() { closes++; }
    };
    const fetch = t.mock.method(globalThis, 'fetch', async () => ({ ok: true, arrayBuffer: async () => new ArrayBuffer(0) }));
    await playSoundEffect('click-2');
    assert.equal(fetch.mock.callCount(), 0);
    const disable = installSoundEffects();
    const pending = playSoundEffect('click-2');
    disable();
    await pending;
    assert.equal(starts, 0);
    const disableAgain = installSoundEffects();
    await playSoundEffect('click-2');
    disableAgain();
    await playSoundEffect('click-1');
    assert.equal(starts, 1);
    assert.equal(closes, 2);
});
