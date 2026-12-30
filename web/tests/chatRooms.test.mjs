import assert from 'node:assert/strict';
import test from 'node:test';
import {chatComposerReducer, initialComposer, makeChatPayload} from '../resources/js/pages/world/components/panels/chatComposer.ts';
import {chatByline, latestChatMessage, replaceChatHistory, tabTimeline, trimTimeline} from '../resources/js/pages/world/components/panels/chatMessages.ts';
import {bossMessage, directPartner, hiddenParams, markUnread, readKey, mergeRaidHistory, roomsFor, roomKey, roomTab, roomTimeline} from '../resources/js/pages/world/components/panels/chatRoomState.ts';

// 同名の村・同じボス・同名ユーザーがいても、部屋の識別に表示名を使わない。
const owner = 1;
const directory = {
    now:1000, receivedAt:2000, village_id:1,
    plazas:[{village_id:1,name:'桜村',is_home:true,stationed_count:0}, {village_id:2,name:'桜村',is_home:false,stationed_count:2}],
    bosses:[{id:1,name:'大蛇',place:'高山',next:1100}, {id:2,name:'大蛇',place:'高山',until:1001},
        {id:3,name:'大蛇',place:'山',until:1000}, {id:4,name:'大蛇',place:'山',next:1000}],
};
const partners = [2,3].map(id=>({id,name:'はる',text_id:'user'+id}));
const rooms = roomsFor('桜村', directory, partners, true, String);
const byKey = new Map(rooms.map(r=>[r.key,r]));
const line = message=>({kind:'message',message});
const post = (id, event=1, sent_at=20)=>bossMessage({id, user_id:2, name:'はる', sent_at,body:'集合'},event);
const direct = {id:7,type:4,user_id:1,recipient_user_id:2,recipient_user_name:'はる',recipient_user_text_id:'user2'};

test('村民限定・交流・討伐を別室とし、部屋が増えても公開タブは一つ', ()=>{
    assert.deepEqual([...new Set(rooms.map(r=>roomTab(r.kind)))],['village','plaza','boss','direct','public']);
    assert.match(byKey.get('plaza:2').scope,/妖精2体/);
    assert.equal(byKey.get('village').scope,'村民限定');
    assert.match(byKey.get('boss:2').scope,/1001に閉室/);
    assert.equal(byKey.has('boss:3'),false);
    assert.equal(byKey.get('boss:4').busy,true);
    assert.equal(byKey.get('boss:1').nextAt,102000);
    assert.equal(byKey.get('boss:2').nextAt,undefined);
    assert.deepEqual(roomsFor(null,undefined,[],false,String).map(r=>r.key),['global']);
});

test('未読は所属村・広場・開催ごとに管理し、既読の逆戻りと自分やシステムの発言を除く', ()=>{
    // 既読位置は他端末からの同期とローカルで確認済みのうち進んだ方を使う。
    const status = {...directory,latest:{'village:1':3,'plaza:2':6,'boss:1':4,'boss:3':10},reads:{'boss:1':4}};
    const rows = [line({type:9,id:7,village_id:1,user_id:1}),line({...post(8,2),user_id:0}),line(post(5,1))];
    const marks = read=>markUnread(rooms,rows,status,owner,read).filter(r=>r.unread).map(r=>r.key);
    assert.deepEqual(marks({}),['village','plaza:2','boss:1']);
    assert.deepEqual(marks({'village:1':3,'plaza:2':6,'boss:1':5}),[]);
    assert.deepEqual(marks({'village:2':3,'plaza:1':6,'boss:2':5}),['village','plaza:2','boss:1']);
    assert.equal(readKey('village',12),'village:12');
});

test('離れた広場・閉室・集計中は表示せず、絞り込みは部屋を開いた時には適用しない', ()=>{
    const rows = [line({type:2,id:1}),line({type:9,id:2,village_id:2}),line({type:9,id:3,village_id:9}),
        line(post(4)),line(post(5,3)),line(post(6,4)),line(direct)];
    const hidden = new Set(['direct:2','plaza:2']);
    assert.deepEqual(roomTimeline(rows,owner,byKey,hidden),[rows[0],rows[3]]);
    assert.deepEqual(roomTimeline(rows,owner,byKey,hidden,byKey.get('plaza:2')),[rows[1]]);
    const left = new Map(byKey);
    left.delete('plaza:2');
    assert.deepEqual(roomTimeline(rows,owner,left,hidden,byKey.get('plaza:2')),[]);
    assert.deepEqual(hiddenParams(new Set([...hidden,'boss:4','bogus','global','normal'])),
        {chat:'direct:2,plaza:2,global,normal',bosses:'4'});
});

test('個人の会話は送受信で同じ相手にまとまり、別の相手の履歴を混ぜない', ()=>{
    const reply = {type:4,id:8,user_id:2,sender_user_name:'はる',sender_user_text_id:'user2',recipient_user_id:1};
    const other = {...reply,id:9,user_id:3};
    assert.deepEqual(directPartner(direct,1),partners[0]);
    assert.deepEqual(directPartner(reply,1),partners[0]);
    assert.equal(directPartner(reply,3),undefined);
    assert.equal(roomKey(direct,1),roomKey(reply,1));
    assert.deepEqual(roomTimeline([line(direct),line(reply),line(other)],1,byKey,new Set(),byKey.get('direct:2')),
        [line(direct),line(reply)]);
});

test('討伐と通常の発言IDが同じでも時系列を保ち、履歴とリアルタイムの再送は重複しない', ()=>{
    const village = {id:1,type:2,created_at:new Date(15000).toISOString()};
    const rows = replaceChatHistory([line(post(1)),line(post(2))], 'village',[village],new Set());
    const mixed = replaceChatHistory(rows,'boss',[post(1),post(2),post(3,2,22)],new Set());
    assert.deepEqual(mixed.map(r=>r.message.id),[1,-1,-2,-3]);
    assert.equal(latestChatMessage(mixed).id,-3);
    const guide = bossMessage({id:8,user_id:null,body:'終了',sent_at:22},2);
    assert.equal(chatByline(guide).partner,'システム');
    assert.deepEqual(mergeRaidHistory([line(post(2))],[post(1),post(2)],new Set()),[line(post(1)),line(post(2))]);
    assert.deepEqual(mergeRaidHistory([],[post(1),guide],new Set([2])),[line(guide)]);
});

test('他の討伐の連投で個別の履歴が消えず、すべての表示は50件まで', ()=>{
    const rows = trimTimeline([line(post(1)),...Array.from({length:60},(_,i)=>line(post(i+2,2)))]);
    assert.equal(rows.length,51);
    assert.equal(tabTimeline(rows,null).length,50);
    assert.deepEqual(roomTimeline(rows,1,byKey,new Set(),byKey.get('boss:1')),[line(post(1))]);
});

test('送信中に切り替えても下書き・APIの対象を分離し、参加資格を失った部屋だけ破棄する', ()=>{
    let state = initialComposer;
    for (const key of ['village','plaza:1','plaza:2','boss:1','boss:2','direct:2']) {
        state = chatComposerReducer(state,{type:'edit',key,text:'下書き '+key});
    }
    assert.deepEqual(makeChatPayload({...state,destination:'plaza',roomId:2}),
        {type:'plaza',message:'下書き plaza:2',village_id:2});
    assert.deepEqual(makeChatPayload({...state,destination:'boss',roomId:1}),
        {type:'boss',message:'下書き boss:1',event_id:1});
    state = chatComposerReducer(state,{type:'clear',key:'boss:1'});
    state = chatComposerReducer(state,{type:'prune',keys:new Set(['plaza:1','boss:1','boss:2'])});
    assert.deepEqual(Object.keys(state.drafts),['village','plaza:1','boss:2','direct:2']);
});
