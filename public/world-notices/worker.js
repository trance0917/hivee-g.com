// /world のタブから受け取った新着だけを表示する。ゲームの通信やキャッシュには介入しない。
const shown = new Set();
const titles = {direct:'個人チャット', return:'収穫完了', follow:'フォロー', village_level:'精霊樹の成長'};

// SPA内の移動とユーザー切替を反映するため、前面のページに現在のワールドを問い合わせる。
function isOwnersWorld(tab, owner) {
    return new Promise(resolve => {
        const {port1, port2} = new MessageChannel();
        const finish = active => {
            clearTimeout(timer);
            port1.close();
            resolve(active);
        };
        // 管理画面など、ワールド以外のページには応答するリスナーがない。
        const timer = setTimeout(() => finish(false), 750);
        port1.onmessage = event => finish(event.data === true);
        try {
            tab.postMessage({type:'world:check-foreground', owner}, [port2]);
        } catch {
            port2.close();
            finish(false);
        }
    });
}

async function hasForegroundWorld(owner) {
    // /world はこの通知専用ワーカーのスコープ外なので、未制御のタブも対象にする。
    const tabs = await self.clients.matchAll({type:'window', includeUncontrolled:true});
    const candidates = tabs.filter(tab => tab.visibilityState === 'visible' && tab.focused);
    return (await Promise.all(candidates.map(tab => isOwnersWorld(tab, owner)))).some(Boolean);
}

self.addEventListener('message', event => {
    const {type, owner, notice} = event.data ?? {};
    if (type !== 'world:notify' || event.source?.type !== 'window' || !Number.isSafeInteger(owner)
        || !Object.hasOwn(titles, notice?.kind) || !Number.isSafeInteger(notice.id)) return;

    const tag = ['hivee', owner, notice.kind, notice.id].join('-');
    if (shown.has(tag)) return;
    shown.add(tag);
    if (shown.size > 512) shown.delete(shown.values().next().value);
    const clientId = event.source.id;
    event.waitUntil((async () => {
        if (await hasForegroundWorld(owner)) return;
        await self.registration.showNotification('Hivee · ' + titles[notice.kind], {
            body: notice.body, tag,
            data: {clientId, owner, kind:notice.kind, id:notice.id, expeditionId:notice.expeditionId},
        });
    })().catch(() => shown.delete(tag)));
});

self.addEventListener('notificationclick', event => {
    const data = event.notification.data;
    event.notification.close();
    if (!data?.clientId) return;
    event.waitUntil((async () => {
        const tab = await self.clients.get(data.clientId);
        if (!tab || tab.type !== 'window') return;
        await tab.focus();
        tab.postMessage({type:'world:notice-click', ...data});
    })());
});
