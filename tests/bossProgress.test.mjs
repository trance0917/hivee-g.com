import assert from 'node:assert/strict';
import test from 'node:test';
import { bossHit, contributionPercent, nextBossPoll } from '../resources/js/pages/world/components/bosses/bossProgress.ts';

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
