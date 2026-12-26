import { buildAtlas, validateManifest, type Atlas, type Manifest, type Snapshot } from './terrainData.ts';

const path = '/game-data/terrain/';
const hour = 3600_000;
const week = 168 * hour;

// JST は夏時間なし。端末のタイムゾーンやログインした曜日には依存しない。
export function fridayBoundary(now: number) {
    const jst = new Date(now + 9 * hour);
    const friday = Date.UTC(jst.getUTCFullYear(), jst.getUTCMonth(), jst.getUTCDate() - (jst.getUTCDay() + 2) % 7, 5) - 9 * hour;
    return friday <= now ? friday : friday - week;
}

function storage(value?: Snapshot): Promise<Snapshot | undefined> {
    // 版・最終確認時刻・全地域を同じトランザクションで置換。中断・容量不足なら旧版が残る。
    return new Promise<Snapshot | undefined>(resolve => {
        const request = indexedDB.open('hivee-terrain-v1', 1);
        let db: IDBDatabase | undefined;
        let tx: IDBTransaction | undefined;
        let closed = false;
        const finish = (result?: Snapshot) => {
            closed = true;
            clearTimeout(timer);
            db?.close();
            resolve(result);
        };
        // プライベートブラウズや別タブによる開通待ちでゲーム開始を止めない。
        const timer = setTimeout(() => {
            finish();
            try { tx?.abort(); } catch { /* 既に終了した取引 */ }
        }, 2000);
        request.onupgradeneeded = () => request.result.createObjectStore('versions');
        request.onerror = request.onblocked = () => finish();
        request.onsuccess = () => {
            db = request.result;
            if (closed) return db.close();
            try {
                tx = db.transaction('versions', value ? 'readwrite' : 'readonly');
                const store = tx.objectStore('versions');
                const read = value ? undefined : store.get('active');
                if (value) store.put(value, 'active');
                tx.oncomplete = () => finish(read?.result ?? value);
                tx.onabort = () => finish();
            } catch {
                // 例外を投げる実装でも、永続化を諦めてメモリで続行する。
                finish();
            }
        };
    }).catch(() => undefined);
}

async function download(name: string): Promise<ArrayBuffer> {
    // 本体は内容別URL。再取得時に壊れたHTTPキャッシュを再利用せず、検証済みの地域は呼出側で省略。
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 8000);
    try {
        const response = await fetch(path + name, { cache: 'no-store', signal: controller.signal });
        if (!response.ok) throw new Error('地形ファイルの取得失敗 ' + response.status);
        return await response.arrayBuffer();
    } finally {
        clearTimeout(timer);
    }
}

export async function fetchSnapshot(previous?: Snapshot, checkedAt = Date.now()): Promise<Snapshot> {
    const manifest: Manifest = JSON.parse(new TextDecoder().decode(await download('manifest.json')));
    await validateManifest(manifest);
    if (manifest.version === previous?.manifest.version) return { ...previous, checkedAt };

    const parts: Snapshot['parts'] = {};
    // 県数が増えても同時転送は最大4件。すべて揃うまでは使用中の辞書に触れない。
    const queue = [...manifest.files];
    async function worker() {
        for (let f = queue.shift(); f; f = queue.shift()) {
            const saved = previous?.parts[f.file];
            if (saved) {
                parts[f.file] = saved;
                continue;
            }
            const data = await download(f.file);
            const bytes = new Uint8Array(data);
            // .gz をそのまま配信する場合と、Content-Encoding で既に展開された場合に対応する。
            if (bytes[0] === 31 && bytes[1] === 139) {
                if (bytes.length !== f.size) throw new Error('地形ファイルが不完全です');
                const stream = new Blob([data]).stream().pipeThrough(new DecompressionStream('gzip'));
                parts[f.file] = await new Response(stream).arrayBuffer();
            } else {
                parts[f.file] = data;
            }
        }
    }
    await Promise.all(Array.from({ length: Math.min(queue.length, 4) }, worker));
    return { manifest, parts, checkedAt };
}

// 同じページの地図間で初期化・更新・タイマーを共有する。ゲームの動的データはここに保持しない。
let current: { snapshot: Snapshot; atlas: Atlas } | undefined;
let boot: Promise<void> | undefined;
let slowStart = false;
let updating: Promise<void> | undefined;
let timer: ReturnType<typeof setTimeout> | undefined;
let retryAt = 0;
let failures = 0;
const listeners = new Set<() => void>();

function nextCheck() {
    if (retryAt) return retryAt;
    if (!current || current.snapshot.checkedAt > Date.now()) return 0;
    return fridayBoundary(current.snapshot.checkedAt) + week;
}

function schedule() {
    clearTimeout(timer);
    if (listeners.size) timer = setTimeout(check, Math.max(0, Math.min(week, nextCheck() - Date.now())));
}

async function refresh(initial: boolean) {
    const before = current;
    try {
        const snapshot = await fetchSnapshot(before?.snapshot);
        const changed = snapshot.manifest.version !== before?.snapshot.manifest.version;
        const atlas = before && !changed ? before.atlas : await buildAtlas(snapshot);
        current = { snapshot, atlas };
        failures = retryAt = 0;
        // 書き込めない端末でも検証済みのメモリ版を使用。確認時刻も保存して同じ週の再取得を避ける。
        void storage(snapshot);
        if (!initial && changed) listeners.forEach(fn => fn());
    } catch (error) {
        // 失敗した週を確認済みにしない。旧版のない時だけ従来のAPIで表示する。
        retryAt = Date.now() + Math.min(hour, 30000 * 2 ** Math.min(7, failures++));
        console.warn('[WorldMap] 地形の更新を再試行します', error);
    }
}

function update(initial = false) {
    return updating ??= refresh(initial).finally(() => {
        updating = undefined;
        schedule();
    });
}

function check() {
    if (nextCheck() <= Date.now()) void update();
    else schedule();
}

async function initialize() {
    const snapshot = await storage();
    if (snapshot) {
        try {
            if (!Number.isSafeInteger(snapshot.checkedAt) || snapshot.checkedAt <= 0) throw new Error('確認日時が不正です');
            current = { snapshot, atlas: await buildAtlas(snapshot) };
            check();
            return;
        } catch {
            // 破損した保存版は差分の再利用対象にもせず、静的ファイルから再構築する。
        }
    }
    await update(true);
}

function start() {
    return boot ??= initialize().then(() => {
        if (slowStart && current) listeners.forEach(fn => fn());
    });
}

export async function getTerrain(): Promise<Atlas | undefined> {
    // 初回に静的配信が遅いときは従来APIで先に表示。取得を続け、完了時に地図を切り替える。
    const ready = current?.atlas;
    if (ready || slowStart) return ready;
    let deadline: ReturnType<typeof setTimeout> | undefined;
    await Promise.race([start(), new Promise<void>(resolve => {
        deadline = setTimeout(() => {
            slowStart = true;
            resolve();
        }, 3000);
    })]);
    clearTimeout(deadline);
    return current?.atlas;
}

// 緊急更新の通知を将来ここに接続できる。マップの移動では更新確認しない。
export async function refreshTerrain() {
    if (!boot) return start();
    await boot;
    await update();
}

function resume() {
    if (document.visibilityState === 'hidden') return;
    if (retryAt) retryAt = Date.now();
    void start().then(check);
}

export function watchTerrain(fn: () => void) {
    listeners.add(fn);
    if (listeners.size === 1) {
        window.addEventListener('online', resume);
        window.addEventListener('pageshow', resume);
        document.addEventListener('visibilitychange', resume);
        void start().then(check);
    }
    return () => {
        listeners.delete(fn);
        if (listeners.size) return;
        clearTimeout(timer);
        window.removeEventListener('online', resume);
        window.removeEventListener('pageshow', resume);
        document.removeEventListener('visibilitychange', resume);
    };
}
