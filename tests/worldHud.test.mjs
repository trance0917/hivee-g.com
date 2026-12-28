import { strict as assert } from 'node:assert';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { useWorldUIStore } from '../resources/js/pages/world/stores/useWorldUIStore.ts';
import { chatByline, latestChatMessage, matchesChatVillage, receivedTimeline, replaceChatHistory, tabTimeline, trimTimeline, previewText } from '../resources/js/pages/world/components/panels/chatMessages.ts';

test('個人タブは再取得した履歴を使い、読み込み中の新着・送信控え・一時案内を重複させない', () => {
    const row = (id, type = 4) => ({kind:'message', message:{id, type}});
    const guide = {kind:'guide', id:1, text:'案内'};
    const before = [row(10), row(90, 2), guide, row(91), row(92)];
    // 91は配信と応答の両方、92は配信のみ。10はサーバーで削除済み。
    const history = Array.from({length:50}, (_, i) => row(41+i).message);
    history[49] = row(91).message;
    const result = replaceChatHistory(before, 'direct', history, new Set([91, 92]));
    const direct = tabTimeline(result, 'direct');
    const ids = direct.filter(r => r.kind === 'message').map(r => r.message.id);
    assert.equal(ids.length, 50);
    assert.equal(new Set(ids).size, 50);
    assert.equal(ids[0], 42);
    assert.deepEqual(direct.slice(-3), [guide, row(91), row(92)]);
    assert.deepEqual(tabTimeline(result, 'village'), [row(90, 2), guide]);
    assert.equal(tabTimeline(result, null).length, 51);
    // 村の会話が流れても個人50件と縮小中の最新発言は独立して残る。
    const more = trimTimeline([...result, ...Array.from({length:300}, (_, i) => row(100+i, 2))]);
    assert.deepEqual(tabTimeline(more, 'direct'), direct);
    assert.equal(latestChatMessage(more).id, 399);
    assert.deepEqual(replaceChatHistory(more, null, [], new Set()), [guide]);
});

// 移籍の直前にサーバーから送出済みだった発言が、新村に遅れて届く場合。
test('村をまたぐ発言だけを除外し、個人・通常・全体は残す', () => {
    assert.equal(matchesChatVillage({type:2, village_id:12},12),true);
    assert.equal(matchesChatVillage({type:2, village_id:12},34),false);
    assert.equal(matchesChatVillage({type:2},12),false);
    assert.equal(matchesChatVillage({type:2},null),false);
    for (const type of [1,3,4]) assert.equal(matchesChatVillage({type},34),true);
});

// 未読数、展開履歴、縮小プレビューの全てで同じ送信者が除外されること。
test('ミュートは発言者にだけ適用し、解除で表示を戻す', () => {
    // ヘルプはタイムライン外。地図の操作案内はミュートにかかわらず残す。
    const guide = {kind:'guide', id:1, text:'採集に行く村を選んでください'};
    const sent = {kind:'message', message:{id:1,type:4,user_id:1,recipient_user_id:2}};
    const other = {kind:'message', message:{id:2,type:4,user_id:3,recipient_user_id:1,unread:true}};
    const rows = [guide, sent, other, ...[2,3,4,7,8].map(type=>({
        kind:'message', message:{id:10+type,type,user_id:2,recipient_user_id:1,unread:type===4},
    }))];
    assert.deepEqual(receivedTimeline(rows, new Set(), false), [guide]);
    const visible = receivedTimeline(rows, new Set([2]), true);
    assert.deepEqual(visible, [guide, sent, other]);
    assert.equal(latestChatMessage(visible), other.message);
    assert.equal(visible.filter(row=>row.message?.unread).length, 1);
    assert.deepEqual(receivedTimeline(rows, new Set(), true), rows);
});

// 縮小欄はフィルターをまたいで実際の発言を1件だけ表示し、通知・案内や遅着した発言では置き換えない。
test('縮小・すべてでは最新の個人宛の本文を伏せ、履歴や未読を変更しない', () => {
    const history = [{kind:'guide', id:1, text:'案内'}, {kind:'notice', notice:{id:30}}];
    assert.equal(latestChatMessage(history), undefined);
    const direct = Object.freeze({id:20, type:4, user_id:2, sender_user_name:'こはる',
        recipient_user_id:1, recipient_user_name:'はち', unread:true, message:'一緒に行こう'});
    const timeline = [
        {kind:'message', message:direct},
        {kind:'message', message:{id:19, type:2, message:'村の投稿'}},
        ...history,
    ];
    const latest = latestChatMessage(timeline);
    assert.equal(latest.message, '一緒に行こう');
    // 横断表示では会話を開くための案内に置き換える。
    assert.equal(previewText(latest), '個人メッセージを見る');
    assert.equal(latest.unread, true);
    assert.deepEqual(chatByline(latest, 1), {kind:'direct', partner:'こはる', label:'個人 受信', isSentDirect:false});
    assert.deepEqual(chatByline(latest, 2), {kind:'direct', partner:'はち', label:'個人 宛先', isSentDirect:true});
});

// プレビューから開くタブと相手の表示は展開時の見出しに合わせる。
test('村・全体・通常の種類と発言者を縮小欄でも判別できる', () => {
    const timeline = [];
    for (const [type, kind, label] of [[2,'village','村'], [3,'global','全体'], [1,'normal','通常（現在地から半径5マス）']]) {
        // 発言の新しさは種類の番号と無関係。
        timeline.push({kind:'message', message:{id:timeline.length+1, type, user_id:12, sender_user_name:null}});
        assert.deepEqual(chatByline(latestChatMessage(timeline), 1), {kind, label, partner:'ユーザー12', isSentDirect:false});
    }
});

// 村と妖精は同時に展開しない。遅れて閉じる操作が届いても、新しい対象は残す。
test('村情報と妖精の操作・バッグを相互に切り替えられる', () => {
    const state = useWorldUIStore.getState;
    state().setFairyPanel({ kind: 'actions', fairyId: 12 });
    state().openWindow('hexInfo');
    state().setFairyPanel(null);
    assert.equal(state().fairyPanel, null);
    assert.equal(state().windows.hexInfo, true);

    state().setFairyPanel({ kind: 'bag', fairyId: 23 });
    assert.equal(state().windows.hexInfo, false);
    state().closeWindow('hexInfo');
    assert.deepEqual(state().fairyPanel, { kind: 'bag', fairyId: 23 });
    state().setFairyPanel(null);
});

// 初期画像はビルド時に変換されない公開アセットなので、両系統の実ファイルを検査する。
test('狩猟・採集の初期画像は別々の256px正方形PNG', () => {
    const portraits = ['hunter', 'gatherer'].map(kind => {
        const png = readFileSync(new URL(`../public/assets/images/characters/avatar-${kind}.png`, import.meta.url));
        assert.equal(png.subarray(0, 8).toString('hex'), '89504e470d0a1a0a');
        assert.equal(png.readUInt32BE(16), 256);
        assert.equal(png.readUInt32BE(20), 256);
        return png;
    });
    assert.ok(!portraits[0].equals(portraits[1]));
});
