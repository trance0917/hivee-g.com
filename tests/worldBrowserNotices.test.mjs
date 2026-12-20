import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import {worldBrowserNotice} from '../resources/js/pages/world/components/social/browserNotices.ts';
import {directNotice, returnNotice, deliverBrowserNotice, setNoticesEnabled, testBrowserNotice} from '../resources/js/pages/world/components/social/browserNotices.ts';

const incoming = {id:15, type:4, user_id:2, recipient_user_id:1, sender_user_name:'こはる', message:'個人宛の本文'};
const returned = {id:19, target:{kind:'result', id:83}, message:'こはくが駐屯地に帰着しました。'};

test('初回フォローと所属村のレベル上昇を端末通知に変換する', () => {
    for (const kind of ['follow', 'village_level']) {
        const notice = {id:20, kind, message:'お知らせ', target:null};
        assert.deepEqual(worldBrowserNotice(notice), {kind, id:20, body:'お知らせ'});
    }
    assert.equal(worldBrowserNotice({id:21, kind:null, message:'改名', target:null}), null);
});

test('自分宛の個人チャットと帰着だけを通知し、個人チャット本文は表示しない', () => {
    const direct = directNotice(1, incoming);
    assert.equal(direct.kind, 'direct');
    assert.match(direct.body, /こはる/);
    assert.ok(!JSON.stringify(direct).includes(incoming.message));
    assert.equal(directNotice(2, incoming), null);
    for (const type of [2,3,7,8]) assert.equal(directNotice(1, {...incoming, type}), null);
    assert.equal(returnNotice({...returned,target:{kind:'user',id:2}}), null);
    assert.equal(returnNotice({...returned,target:null}), null);
    assert.deepEqual(returnNotice(returned), {kind:'return',id:19,body:returned.message,expeditionId:83});
});

test('許可した所有者のライブ受信だけを送り、ゲーム画面を離れた後や設定オフ時は抑止する', async t => {
    const values = new Map(), posted = [];
    const worker = {state:'activated',addEventListener(){},removeEventListener(){},postMessage:value => posted.push(value)};
    const previews = [];
    const registration = {active:worker,showNotification:async (title,options)=>previews.push({title,...options})};
    let permissionCalls = 0;
    const notifications = {permission:'default',async requestPermission(){permissionCalls++;return this.permission='granted';}};
    const globals = {
        window:{isSecureContext:true,Notification:notifications}, Notification:notifications,
        ServiceWorkerRegistration: class {showNotification(){}},
        navigator:{serviceWorker:{register:async()=>registration,getRegistration:async()=>registration}},
        localStorage:{getItem:k=>values.get(k),setItem:(k,v)=>values.set(k,v)},
    };
    for (const [key,value] of Object.entries(globals)) {
        const original = Object.getOwnPropertyDescriptor(globalThis,key);
        Object.defineProperty(globalThis,key,{value,configurable:true});
        t.after(()=>{if(original)Object.defineProperty(globalThis,key,original);else delete globalThis[key];});
    }
    const session = new AbortController();
    const notice = directNotice(1,incoming);
    await deliverBrowserNotice(1,notice,session.signal);
    assert.equal(permissionCalls,0);
    assert.equal(posted.length,0);
    assert.equal(await setNoticesEnabled(1,true),true);
    await testBrowserNotice(1);
    assert.equal(previews[0].title,'Hivee · テスト通知');
    await assert.rejects(testBrowserNotice(2));
    registration.showNotification = async () => {throw new Error('denied');};
    await assert.rejects(testBrowserNotice(1),/denied/);
    // 個人チャットの通知準備中にミュートした相手は、ワーカーへ渡す直前にも除外する。
    let muted = false;
    const inFlight = deliverBrowserNotice(1,notice,session.signal,()=>!muted);
    muted = true;
    await inFlight;
    assert.equal(posted.length,0);
    await deliverBrowserNotice(1,notice,session.signal);
    await deliverBrowserNotice(2,notice,session.signal);
    await deliverBrowserNotice(1,null,session.signal);
    await deliverBrowserNotice(1,notice,AbortSignal.abort());
    assert.equal(posted.length,1);
    await setNoticesEnabled(1,false);
    await deliverBrowserNotice(1,notice,session.signal);
    assert.equal(posted.length,1);
    notifications.permission='denied';
    assert.equal(await setNoticesEnabled(1,true),false);
    assert.equal(permissionCalls,1);
});

function noticeWorker(tabs) {
    const handlers = new Map(), displayed = [];
    const self = {
        addEventListener:(type,fn)=>handlers.set(type,fn),
        registration:{showNotification:async (title,options)=>displayed.push({title,...options})},
        clients:{
            get:async id=>tabs.find(tab=>tab.id===id),
            async matchAll(options) {
                assert.equal(options.includeUncontrolled, true);
                assert.equal(options.type, 'window');
                return tabs;
            },
        },
    };
    vm.runInNewContext(readFileSync(new URL('../public/world-notices/worker.js',import.meta.url),'utf8'), {self,MessageChannel,setTimeout,clearTimeout});
    function message(source, notice) {
        let done;
        handlers.get('message')({source,data:{type:'world:notify',owner:1,notice},waitUntil:promise=>{done=promise;}});
        return done;
    }
    return {handlers, displayed, message};
}

test('2つのタブに届いた同一イベントは1件、帰着のクリックは受信タブに対応する遠征IDを渡す', async () => {
    const clicked = [];
    const tab = {type:'window',id:'world-tab',visibilityState:'hidden',focused:false,
        async focus(){clicked.push('focus');},postMessage:m=>clicked.push(m)};
    const other = {...tab, id:'other-tab', visibilityState:'visible', focused:false};
    const {handlers, displayed, message} = noticeWorker([tab, other]);
    await Promise.all([
        message(tab,returnNotice(returned)), message(other,returnNotice(returned)),
        message(tab,directNotice(1,{...incoming,id:returned.id})),
    ]);
    assert.equal(displayed.length,2);
    assert.notEqual(displayed[0].tag,displayed[1].tag);
    let action;
    handlers.get('notificationclick')({notification:{...displayed[0],close(){}},waitUntil:p=>action=p});
    await action;
    assert.equal(clicked[0],'focus');
    assert.equal(clicked[1].expeditionId,83);
    assert.equal(clicked[1].owner,1);
    assert.equal(handlers.has('push'),false);
});

test('本人のワールドが手前にあれば背景タブから届いた新着も抑止し、画面を離れた後は次の新着だけを表示する', async () => {
    const background = {type:'window', id:'background', visibilityState:'hidden', focused:false};
    const foreground = {type:'window', id:'foreground', visibilityState:'visible', focused:true,
        postMessage(request, [port]) {
            assert.equal(request.type, 'world:check-foreground');
            port.postMessage(request.owner === 1);
            port.close();
        }};
    const {displayed, message} = noticeWorker([background, foreground]);
    const dm = directNotice(1, incoming);
    await message(background, dm);
    await message(foreground, returnNotice(returned));
    assert.equal(displayed.length, 0);
    foreground.focused = false;
    await message(background, dm);
    assert.equal(displayed.length, 0);
    await message(background, {...dm, id:dm.id+1});
    assert.equal(displayed.length, 1);
});

test('別アカウントのワールドや、ワールドから遷移したページが手前なら通知する', async () => {
    const game = {type:'window', id:'background', visibilityState:'hidden', focused:false};
    const front = {type:'window', id:'front', visibilityState:'visible', focused:true,
        url:'https://example.test/world', postMessage(request, [port]) { port.postMessage(request.owner === 2); port.close(); }};
    const {displayed, message} = noticeWorker([game, front]);
    await message(game, directNotice(1, incoming));
    front.postMessage = () => {}; // SPA遷移後はワールドのリスナーが解除されている。
    await message(game, returnNotice(returned));
    assert.equal(displayed.length, 2);
});
