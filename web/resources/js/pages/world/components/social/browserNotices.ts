import type {Notice} from './worldSocial';

const workerUrl = '/world-notices/worker.js';
export const OPEN_DIRECT_CHAT = 'world:open-direct-chat';

type LiveChat = {
    id: number; type: number; user_id: number; recipient_user_id: number | null;
    sender_user_name: string | null;
};
export type BrowserNotice = {
    kind: 'direct' | 'return' | 'follow' | 'village_level'; id: number; body: string; expeditionId?: number;
};

export function directNotice(owner: number, message: LiveChat): BrowserNotice | null {
    if (message.type !== 4 || message.recipient_user_id !== owner || message.user_id === owner) return null;
    return {kind:'direct', id:message.id, body:(message.sender_user_name || '村民')+'さんから個人チャットが届きました。'};
}

export function returnNotice(notice: Notice): BrowserNotice | null {
    if (notice.target?.kind !== 'result') return null;
    return {kind:'return', id:notice.id, body:notice.message, expeditionId:notice.target.id};
}

export function worldBrowserNotice(notice: Notice): BrowserNotice | null {
    if (notice.kind === 'follow' || notice.kind === 'village_level') {
        return {kind:notice.kind, id:notice.id, body:notice.message};
    }
    return returnNotice(notice);
}

export function browserPermission(): NotificationPermission | 'unsupported' {
    return window.isSecureContext && 'Notification' in window && 'serviceWorker' in navigator
        && typeof Notification.requestPermission === 'function' && typeof ServiceWorkerRegistration !== 'undefined'
        && 'showNotification' in ServiceWorkerRegistration.prototype ? Notification.permission : 'unsupported';
}

const preferenceKey = (owner: number) => 'hivee.world.browser-notices.'+owner;

export function noticesEnabled(owner: number): boolean {
    try { return localStorage.getItem(preferenceKey(owner)) === 'on'; }
    catch { return false; }
}

let workerPromise: Promise<ServiceWorker> | undefined;
function activeWorker(): Promise<ServiceWorker> {
    if (!workerPromise) workerPromise = navigator.serviceWorker.register(workerUrl).then(registration => {
        const worker = registration.active ?? registration.installing ?? registration.waiting;
        if (!worker) throw new Error('通知を準備できませんでした。');
        return new Promise<ServiceWorker>((resolve,reject) => {
            const changed = () => {
                if (worker.state !== 'activated' && worker.state !== 'redundant') return;
                worker.removeEventListener('statechange', changed);
                if (worker.state === 'activated') resolve(worker);
                else reject(new Error('通知を準備できませんでした。'));
            };
            worker.addEventListener('statechange', changed);
            changed();
        });
    }).catch(error => { workerPromise = undefined; throw error; });
    return workerPromise;
}

export async function testBrowserNotice(owner: number): Promise<void> {
    if (!noticesEnabled(owner) || browserPermission() !== 'granted') {
        throw new Error('ブラウザ通知をオンにしてください。');
    }
    await activeWorker();
    const registration = await navigator.serviceWorker.getRegistration(workerUrl);
    if (!registration?.active) throw new Error('通知の準備が完了していません。再度お試しください。');
    await registration.showNotification('Hivee · テスト通知', {
        body: 'この端末でHiveeの通知を受け取れます。',
        tag: 'hivee-test-' + owner,
    });
}

export async function setNoticesEnabled(owner: number, enable: boolean) {
    if (enable) {
        const current = browserPermission();
        if (current === 'unsupported') return false;
        const permission = current === 'default' ? await Notification.requestPermission() : current;
        if (permission !== 'granted') return false;
        await activeWorker();
    }
    localStorage.setItem(preferenceKey(owner), enable ? 'on' : 'off');
    return enable;
}

/** 呼び出し元は本人向けのライブ配信だけ。履歴の取得やタブ復帰は通知の契機にしない。 */
// ワーカー起動を待つ間にミュートされた通知を送らない。
export async function deliverBrowserNotice(owner: number, notice: BrowserNotice | null, signal: AbortSignal, allowed = () => true): Promise<void> {
    if (!notice || signal.aborted || !noticesEnabled(owner) || browserPermission() !== 'granted') return;
    try {
        const worker = await activeWorker();
        if (signal.aborted || !allowed() || !noticesEnabled(owner) || browserPermission() !== 'granted') return;
        if (worker.state === 'redundant') {
            workerPromise = undefined;
            return deliverBrowserNotice(owner, notice, signal, allowed);
        }
        worker.postMessage({type:'world:notify', owner, notice});
    } catch {
        // 通知が端末で使えなくてもゲーム内のチャット・帰着履歴は利用できる。
        workerPromise = undefined;
    }
}
