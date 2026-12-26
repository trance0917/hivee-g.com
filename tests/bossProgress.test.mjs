import assert from 'node:assert/strict';
import test from 'node:test';
import { cellToLatLng, latLngToCell } from 'h3-js';
import { activeBossesAt, bossCenter, bossHit, contributionPercent, nextBossPoll } from '../resources/js/pages/world/components/bosses/bossProgress.ts';

test('全国一覧は遠隔地と参加0人の開催も表示し、終了時刻ちょうどで外す', () => {
    // 再取得の合間に残り時間が尽きても、古い場所へ案内しない。
    const north = {id:1, place:'北海道', starts_at:100, ends_at:200, hp:1, participants:0};
    const south = {...north, id:2, place:'沖縄県', ends_at:250, participants:5};
    const events = [north, south, {...south, id:3, hp:0}];
    assert.deepEqual(activeBossesAt(events, 99), []);
    assert.deepEqual(activeBossesAt(events, 100), [north, south]);
    assert.deepEqual(activeBossesAt(events, 199), [north, south]);
    assert.deepEqual(activeBossesAt(events, 200), [south]);
    assert.deepEqual(activeBossesAt(events, 250), []);
});

test('地図へ移動する座標はピンと同じH3中心を経度・緯度順で使う', () => {
    // 登録座標の丸めがあっても同じマスへ移動し、H3が不正な場合だけ登録座標を使う。
    const hex = latLngToCell(34.7, 135.5, 8);
    const [lat, lng] = cellToLatLng(hex);
    assert.deepEqual(bossCenter({hex, lat:34.7, lng:135.5}), [lng, lat]);
    assert.deepEqual(bossCenter({hex:'', lat:34.7, lng:135.5}), [135.5, 34.7]);
});

test('地形による攻撃力は武器・果実・相性に乗算し、1撃を最後に一度だけ切り捨てる', () => {
    // 武器なし、同じ地形2マス、周囲がすべて同じ地形、最低ダメージの順に確認する。
    assert.equal(bossHit(1, 0, 0, 100, 0), 20);
    assert.equal(bossHit(1, 0, 0, 100, 5), 21);
    assert.equal(bossHit(1, 10, 30, 125, 0), 35);
    assert.equal(bossHit(1, 10, 30, 125, 10), 39);
    assert.equal(bossHit(21, 50, 0, 100, 30), 117);
    assert.equal(bossHit(1, 0, 0, 1, 30), 1);
});

test('貢献率は実際に境界を超えるまで次の抽選段階に見せない', () => {
    assert.equal(contributionPercent(990, 100000), '0.99');
    for (const percent of [1, 3, 7, 15, 25, 100]) {
        assert.equal(contributionPercent(percent * 1000 - 1, 100000), (percent - 0.01).toFixed(2));
        assert.equal(contributionPercent(percent * 1000, 100000), percent.toFixed(2));
    }
});

test('最初の回復時に派遣候補を更新し、満タンの間は状況だけを更新する', () => {
    // サーバー時刻100で開始し、2体目のほうが先に回復する。
    const data = {now:100, event:{starts_at:90, next_at:1000}, party:[],
        fairies:[{next_recovery_at:160},{next_recovery_at:138}]};
    assert.deepEqual(nextBossPoll(data), {delay:30000,statusOnly:true});
    assert.deepEqual(nextBossPoll({...data,now:130}), {delay:8800,statusOnly:false});
    assert.deepEqual(nextBossPoll({...data,now:138}), {delay:800,statusOnly:false});
    assert.deepEqual(nextBossPoll({...data,now:130,fairies:[{next_recovery_at:null}]}), {delay:30000,statusOnly:true});
    assert.equal(nextBossPoll({...data,party:[{returns_at:110}]}).statusOnly, false);
    assert.equal(nextBossPoll({...data,now:80}).statusOnly, false);
});
