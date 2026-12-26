import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { gzipSync } from 'node:zlib';
import { cellToLatLng, latLngToCell } from 'h3-js';
import { buildAtlas, combineTerrain } from '../resources/js/pages/world/map/terrainData.ts';
import { fridayBoundary, fetchSnapshot } from '../resources/js/pages/world/map/terrainCache.ts';

// 実際のH3を使い、圧縮ファイル・自動展開済みファイルの両方をサーバーと同じ形式で作る。
const home = '882e6105edfffff', ring = '882e610517fffff';
const west = latLngToCell(0, 179.9, 8), east = latLngToCell(0, -179.9, 8);
const all = { west: -180, east: 180, north: 90, south: -90 };
const stamp = '2026-12-24T20:00:00.000Z';
const hash = data => createHash('sha256').update(data).digest('hex');
function fixture(color = '#eeffff', extra = []) {
    const files = [], body = new Map();
    function add(type, region, rows) {
        const raw = Buffer.from(JSON.stringify(rows));
        const version = hash(raw), file = [type, region, version].join('-') + '.json.gz';
        const gzip = gzipSync(raw);
        body.set(file, type === 'cells' ? gzip : raw);
        files.push({ type, region, version, file, count: rows.length, updated_at: stamp,
            size: gzip.length, raw_size: raw.length, checksum: 'sha256:' + version });
    }
    const plain = { code: 'plain', name: '平地', can_pass: true, color, is_developable: true,
        is_territory_eligible: true, settlement_locked: false };
    add('terrains', 'global', [plain, { ...plain, code: 'trench', settlement_locked: true }]);
    add('cells', 'jp-27', [home, ring].map(hex_id => ({ hex_id, terrain_code: 'plain' })));
    add('cells', 'unassigned', [west, east, ...extra].map(hex_id => ({ hex_id, terrain_code: 'trench' })));
    const version = hash(JSON.stringify(files.map(f => f.file)));
    body.set('manifest.json', JSON.stringify({ schema: 1, files, version, updated_at: stamp }));
    return body;
}
function network(t) {
    const mock = { calls: [], body: fixture() };
    t.mock.method(globalThis, 'fetch', async url => {
        const file = url.split('/').at(-1);
        mock.calls.push(file);
        if (!mock.body.has(file)) throw Error('offline');
        return new Response(mock.body.get(file));
    });
    return mock;
}

test('金曜JST 05時ちょうど、週末、月・年をまたぐ基準日', () => {
    const start = Date.parse(stamp);
    const week = 7 * 86400000;
    for (const delta of [-1, 0, 1, 3 * 86400000, week - 1, week, 2 * week + 42]) {
        assert.equal(fridayBoundary(start + delta), start + Math.floor(delta / week) * week);
    }
});

test('同版はmanifestだけ、マスタ変更だけならその1件だけ取得し旧版を維持する', async t => {
    const net = network(t);
    const first = await fetchSnapshot();
    const atlas = await buildAtlas(first);
    assert.equal(net.calls.length, 4);
    net.calls.length = 0;
    const same = await fetchSnapshot(first, 1234);
    assert.equal(same.checkedAt, 1234);
    assert.deepEqual(net.calls, ['manifest.json']);
    net.body = fixture('#112233');
    const latest = await fetchSnapshot(first);
    assert.equal(net.calls.length, 3);
    assert.match(net.calls[2], /^terrains-global-/);
    assert.equal(atlas.points.get(home).terrain.color, '#eeffff');
    assert.equal((await buildAtlas(latest)).points.get(home).terrain.color, '#112233');
    net.body.clear();
    await assert.rejects(fetchSnapshot(latest), /offline/);
    assert.equal((await buildAtlas(latest)).points.size, 4);
});

test('破損・不正な名前・地域の重複を検出し、正常版と混ぜない', async t => {
    const net = network(t);
    const active = await fetchSnapshot();
    const broken = structuredClone(active);
    new Uint8Array(broken.parts[broken.manifest.files[1].file])[12] ^= 1;
    await assert.rejects(buildAtlas(broken));
    broken.manifest.files[0].file = '../invalid';
    await assert.rejects(buildAtlas(broken));
    net.body = fixture('#abcdef', [home]);
    await assert.rejects(buildAtlas(await fetchSnapshot(active)));
    assert.equal((await buildAtlas(active)).points.size, 4);
});

test('駐屯と精霊樹を区別し、開村判定・期限・個別指定・境界を反映する', async t => {
    network(t);
    const atlas = await buildAtlas(await fetchSnapshot());
    const center = { hex_id: home, name: '村', center_hex_id: home, flag_url: '/flag', level: 7 };
    const cells = [center, { hex_id: ring, center_hex_id: home, has_village_items: true,
        is_developable: false, can_pass: false, is_territory_eligible: false },
        { hex_id: east, is_developable: true }];
    const map = (selecting = false) => new Map(combineTerrain(atlas, all, { cells }, selecting).map(c => [c.hex_id, c]));
    const rows = map();
    assert.equal(rows.get(home).level, 7);
    assert.equal(rows.get(home).is_developable, true);
    assert.equal(rows.get(ring).center_hex_id, home);
    assert.equal(rows.get(ring).is_developable, false);
    assert.equal(rows.get(ring).can_pass, false);
    assert.equal(rows.get(ring).can_station, false);
    assert.equal(rows.get(ring).is_territory_eligible, false);
    assert.equal(rows.get(ring).has_village_items, true);
    assert.equal(rows.get(east).can_station, false);
    center.expired = true;
    assert.equal(map().get(ring).center_hex_id, undefined);
    assert.equal(map().get(home).can_station, false);
    cells.splice(0, cells.length, { hex_id: ring, can_found: true });
    assert.equal(map().get(home).flag_url, undefined);
    assert.equal(map().get(ring).can_station, true);
    assert.equal(map(true).get(home).can_found, false);
    assert.equal(map(true).get(ring).can_found, true);
    const [lat, lng] = cellToLatLng(home);
    const close = { south: lat - .0001, north: lat + .0001, west: lng - .0001, east: lng + .0001 };
    assert.deepEqual(combineTerrain(atlas, close, { cells }, false).map(c => c.hex_id), [home]);
    assert.equal(combineTerrain(atlas, { ...all, west: 179, east: -179 }, { cells }, false).length, 2);
});

test('IndexedDBなしでも同時起動と再描画で静的データを再取得しない', async t => {
    const net = network(t);
    const { getTerrain } = await import('../resources/js/pages/world/map/terrainCache.ts?memory');
    const [a,b] = await Promise.all([getTerrain(), getTerrain()]);
    assert.equal(a.points.size, 4);
    assert.equal(a, b);
    assert.equal(await getTerrain(), a);
    assert.equal(net.calls.length, 4);
});

test('初回の配信が遅い間は従来APIを許可し、完了後はメモリ版へ切り替える', async t => {
    // 先にタイムアウトしても転送を中止せず、2回目の起動で同じファイルを取り直さない。
    const net = network(t);
    const { getTerrain } = await import('../resources/js/pages/world/map/terrainCache.ts?slow');
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const first = getTerrain();
    t.mock.timers.tick(3000);
    assert.equal(await first, undefined);
    await new Promise(resolve => setImmediate(resolve));
    t.mock.timers.reset();
    for (let i = 0; i < 100 && !await getTerrain(); i++) await new Promise(resolve => setTimeout(resolve, 5));
    assert.equal((await getTerrain()).points.size, 4);
    assert.equal(net.calls.length, 4);
});
