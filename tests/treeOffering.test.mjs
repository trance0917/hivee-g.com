import {strict as assert} from 'node:assert';
import {test} from 'node:test';
import {MAX_QUANTITY, MAX_TYPES, growthHint, offeringKey, quantityLimit, summarize} from '../resources/js/pages/world/components/tree/offeringSelection.ts';

// 既に必要EXPに達した村。条件を消した場合と、必要数を満たすまで下げた場合を確認する。
test('節目の素材が不足しているときだけ条件を案内する', () => {
    assert.match(growthHint(null), /次の奉納/);
    assert.match(growthHint({rows: [{required: 2, offered: 2}]}), /次の奉納/);
    assert.match(growthHint({rows: [{required: 2, offered: 2}, {required: 3, offered: 2}]}), /奉納条件/);
});

// サーバーの予約控除後の残数を超える入力は、最大数への丸めや部分送信をしない。
const stock = [
    {item_id:4, available:'3', unit_exp:20, source:'harvest', rarity:'rare'},
    {item_id:2, available:'18446744073709551615', unit_exp:100, source:'harvest', rarity:'super_rare'},
];
const choices = (items,remaining_exp=500) => ({items, remaining_exp, exp:0, next_milestone:5, goals:[]});
test('倉庫の可用数と一回の上限を守り、不正な選択を一括で止める',()=>{
    assert.equal(quantityLimit(stock[0]),3);
    assert.equal(quantityLimit(stock[1]),MAX_QUANTITY);
    assert.equal(summarize(choices(stock),{}).valid,false);
    assert.equal(summarize(choices(stock),{2:String(MAX_QUANTITY)}).valid,true);
    assert.equal(summarize(choices(stock),{2:String(MAX_QUANTITY+1)}).valid,false);
    for (const input of ['-1','1.5','4','1e2']) {
        const result = summarize(choices(stock),{2:'3',4:input});
        assert.equal(result.valid,false);
        assert.deepEqual(result.lines,[]);
    }
    const items = Array.from({length:MAX_TYPES+1},(_,i)=>({...stock[0],item_id:i+1}));
    const amounts = Object.fromEntries(items.map(item=>[item.item_id,'1']));
    assert.equal(summarize(choices(items),amounts).valid,false);
    assert.equal(summarize(choices(items),{...amounts,1:''}).valid,true);
});

test('好みの単価を二重補正せず、精霊樹が上限に達しても功績を全額残す',()=>{
    // 1.2倍の3品と1.5倍の1品、通常品の補正済み単価をまとめて確認する。
    const items = [12,36,120,450,10].map((unit_exp,i)=>({
        unit_exp, item_id:i+1, available:'2', preferred:i!==4, percent:[120,120,120,150,100][i],
    }));
    const quantities = {1:'1',2:'1',3:'1',4:'2',5:'1'};
    for (const [remaining,treeExp] of [[2000,1078],[1078,1078],[10,10],[0,0]]) {
        const result = summarize(choices(items,remaining),quantities);
        assert.equal(result.valid,true);
        assert.equal(result.quantity,6);
        assert.equal(result.exp,1078);
        assert.equal(result.treeExp,treeExp);
        assert.deepEqual(result.lines[3],{item_id:4,quantity:2,unit_exp:450});
    }
});

// Lv.10で必要なボス素材を満たしても、同じ種類のLv.15の条件には繰り越さない。
const bossItems = [11,12,13].map((item_id,i)=>({
    item_id, category:'other', source:'boss', rarity:i === 2 ? 'epic' : 'rare', unit_exp:0, available:'6',
}));
const nextGoal = {
    level:10, target_exp:100,
    rows:[
        {source:'harvest',rarity:'rare',required:3,offered:0},
        {source:'boss',rarity:'rare',required:6,offered:2},
    ],
};
const gated = {
    ...choices([...stock, ...bossItems, {...stock[0],item_id:6}]), next_milestone:10, exp:90,
    goals:[nextGoal,{level:15,target_exp:150,rows:[{...nextGoal.rows[1],offered:0}]}],
};
test('同グレードのボス素材を品名を問わず合算し、超過分の送信を止める',()=>{
    const selection = summarize(gated,{11:'2',12:'1'});
    assert.equal(selection.valid,true);
    assert.equal(selection.items.includes(bossItems[2]),false);
    assert.equal(selection.quantity,3);
    assert.equal(selection.exp,0);
    assert.equal(selection.limitFor(bossItems[0]),3);
    assert.equal(selection.limitFor(bossItems[1]),2);
    assert.deepEqual(selection.preview.rows.map(row=>row.offered),[0,5]);
    const tooMany = summarize(gated,{11:'3',12:'2',4:'3'});
    assert.equal(tooMany.valid,false);
    assert.deepEqual(tooMany.lines,[]);
    assert.equal(tooMany.limitFor(bossItems[1]),1);
    assert.equal(summarize(gated,{11:'4'}).limitFor(bossItems[1]),0);
});
test('収穫物とボス素材を分け、最初の未達条件に必要なEXPで成長を止める',()=>{
    const short = summarize(gated,{4:'3',11:'2'});
    assert.deepEqual(short.preview.rows.map(row=>row.offered),[3,4]);
    assert.equal(short.exp,60);
    assert.equal(short.treeExp,10);
    assert.equal(short.blocked.level,10);
    const enough = summarize(gated,{4:'2',6:'1',11:'1',12:'3',2:'1'});
    assert.deepEqual(enough.preview.rows.map(row=>row.offered),[3,6]);
    assert.equal(enough.exp,160);
    assert.equal(enough.treeExp,60);
    assert.equal(enough.blocked.level,15);
    assert.equal(gated.goals[0].rows[0].offered,0);
    const noCurrentGoal = summarize({...gated,next_milestone:5},{4:'3'});
    assert.equal(noCurrentGoal.preview,undefined);
    assert.equal(noCurrentGoal.items.some(item=>item.source==='boss'),false);
    assert.equal(noCurrentGoal.treeExp,10);
});

test('品目順に依存せず、同じ奉納だけに同じ受付番号の保存先を使う',()=>{
    const summary = summarize(choices(stock),{4:'2',2:'1'});
    assert.equal(summary.quantity,3);
    assert.equal(summary.exp,140);
    assert.deepEqual(summary.lines,[{item_id:2,quantity:1,unit_exp:100},{item_id:4,quantity:2,unit_exp:20}]);
    const key = offeringKey(1,'home',null,summary.lines);
    assert.equal(key,offeringKey(1,'home',null,summarize(choices([...stock].reverse(),0),{2:'1',4:'2'}).lines));
    assert.notEqual(key,offeringKey(2,'home',null,summary.lines));
    assert.notEqual(key,offeringKey(1,'away',null,summary.lines));
    assert.notEqual(key,offeringKey(1,'home','transfer',summary.lines));
    assert.notEqual(key,offeringKey(1,'home',null,summarize(choices(stock),{2:'2',4:'2'}).lines));
    assert.notEqual(key,offeringKey(1,'home',null,summarize(choices([{...stock[0],unit_exp:22},stock[1]]),{4:'2',2:'1'}).lines));
});
