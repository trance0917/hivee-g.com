import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync, readdirSync } from 'node:fs';
import { latLngToCell, gridDisk } from 'h3-js';
import { mapPayload } from '../database/export-world-map.mjs';

// 本番移行用データには管理設定だけを入れ、プレイヤーが作った村の情報を転送しない。
const center = latLngToCell(34.699549, 135.486715, 8);
const cells = gridDisk(center, 1).map((hex_id, id) => ({
    hex_id, id:id+1, terrain_code:'plain', prefecture_id:27, name:'秘密の村', flag_filename:'private.png',
    center_village_id:1, level:88, exp:50000, mayor_user_id:888, can_pass:null, is_developable:0, is_territory_eligible:1,
}));
const exportMap = rows => mapPayload([{code:'plain',name:'平地'}], rows, [{id:27,name:'大阪府'}]);

test('廃止した14地形の再出力を防ぎ、通常品とエピックの画像を残す地形と照合する', () => {
    // 新規構築で使う旧初期データと差分を突き合わせ、他地形の画像の巻き込みを検出する。
    const read = name => readFileSync(new URL('../database/data/' + name, import.meta.url), 'utf8');
    const original = JSON.parse(read('2026_11_30_terrain_harvest.json'));
    const epics = new Map([...read('2026_12_01_terrain_epics.sql')
        .matchAll(/UPDATE terrains SET epic_item_id = \(SELECT id FROM items WHERE code = '([^']+)'\)\s+WHERE code = '([^']+)'/g)]
        .map(([, item, terrain]) => [terrain, item]));
    // 既に実行された13地形分を変更せず、追加分だけを次のマイグレーションで取り除く。
    const first = JSON.parse(read('2026_12_22_retired_terrains.json'));
    const extra = JSON.parse(read('2026_12_22_retired_service_area.json'));
    assert.deepEqual(Object.keys(extra), ['service-area']);
    assert.equal(Object.keys(first).length, 13);
    const retired = {...first, ...extra};
    const images = new Set(readdirSync(new URL('../public/assets/images/items/harvest/', import.meta.url)));
    const oldCodes = 'airport amusement castle dam hospital landmark mall metropolis industrial riverside stadium station university service-area'.split(' ');
    assert.deepEqual(Object.keys(retired).sort(), oldCodes.sort());
    for (const [code, entry] of Object.entries(original)) {
        const codes = Object.values(entry.harvest).flatMap(group => Object.values(group).map(item => item.item_id));
        assert.ok(epics.has(code));
        codes.push(epics.get(code));
        if (oldCodes.includes(code)) {
            assert.equal(retired[code].replacement, code === 'castle' ? 'ruin' : 'plain');
            assert.deepEqual([...retired[code].items].sort(), codes.sort());
            assert.throws(() => mapPayload([{code}], cells, []), /廃止前/);
        }
        for (const item of codes) {
            assert.equal(images.has(item + '.webp'), !oldCodes.includes(code), item);
        }
    }
    assert.equal(new Set(Object.values(retired).flatMap(row => row.items)).size, 98);
    const parks = cells.map(cell => ({...cell, terrain_code:'park'}));
    const convert = name => mapPayload([{code:'park', name}], parks, [{id:27, name:'大阪府'}]);
    assert.throws(() => convert('公園・緑地'), /廃止前/);
    assert.equal(convert('緑地').villages.length, 7);
});

// 各地形の全7枠に対して、公開ディレクトリにある画像そのものを検査する。
function checkHarvestImages(harvest, codes) {
    for (const group of [harvest.hunter, harvest.gatherer]) {
        assert.deepEqual(Object.keys(group).sort(), ['normal', 'rare', 'super_rare']);
    }
    for (const item of [...Object.values(harvest.hunter), ...Object.values(harvest.gatherer), harvest.epic]) {
        codes.add(item.code);
        const data = readFileSync(new URL('../public/assets/images/items/harvest/' + item.code + '.webp', import.meta.url));
        assert.equal(data.toString('ascii', 8, 16), 'WEBPVP8X', item.code);
        assert.ok(data[20] & 0x10, item.code);
        assert.equal(data.readUIntLE(24, 3) + 1, 256, item.code);
        assert.equal(data.readUIntLE(27, 3) + 1, 256, item.code);
    }
}

test('6地形は通行可・開村不可・編入不可。全42品に256pxの透過WebPがある', () => {
    // ゲーム内の画像パスと同じ品目コードで、画像の重複・欠落・規格違いを検出する。
    const catalog = JSON.parse(readFileSync(new URL('../database/data/2026_12_22_fantasy_terrains.json', import.meta.url)));
    assert.deepEqual(Object.keys(catalog).sort(), ['cave','demon-realm','great-farm','sacred-peak','sanctuary','trench']);
    const codes = new Set();
    for (const [code, {terrain, harvest}] of Object.entries(catalog)) {
        const row = {...cells[0], terrain_code:code, is_developable:null, is_territory_eligible:null};
        const exportCell = (cell, overrides = {}) => mapPayload([{code, ...terrain, ...overrides}], [cell], [{id:27,name:'大阪府'}]);
        assert.equal(exportCell(row).villages[0].terrain_code, code);
        for (const bad of [{can_pass:0}, {is_developable:1}, {is_territory_eligible:1}]) {
            assert.throws(() => exportCell({...row, ...bad}), /固定地形/);
            assert.throws(() => exportCell(row, bad), /固定地形/);
        }
        checkHarvestImages(harvest, codes);
    }
    assert.equal(codes.size, 42);
});

// 湖の初期値と従来の個別上書きの両方を維持する。地形の登録だけで固定制限をかけない。
// 墓地も同じ編入ルールを使うので、実際の移行データと7品の画像を地形ごとに検査する。
for (const [code, name] of [['lake', '湖'], ['cemetery', '墓地']]) {
    test(name + 'は村の周囲に使え、固定6地形と違ってマスごとの設定も書き出せる', () => {
        const catalog = JSON.parse(readFileSync(new URL(`../database/data/2026_12_22_${code}_terrain.json`, import.meta.url)));
        assert.deepEqual(Object.keys(catalog), [code]);
        const {terrain, harvest} = catalog[code];
        assert.equal(terrain.name, name);
        assert.deepEqual([terrain.can_pass, terrain.is_developable, terrain.is_territory_eligible], [true, false, true]);
        const rows = cells.map((cell, i) => ({...cell, terrain_code:code, is_developable:null, is_territory_eligible:i ? null : 0}));
        const map = mapPayload([{code, ...terrain}], rows, [{id:27, name:'大阪府'}]);
        assert.equal(map.terrains[0].is_territory_eligible, true);
        assert.deepEqual(map.villages.map(row => row.is_territory_eligible), [0, null, null, null, null, null, null]);
        const codes = new Set();
        checkHarvestImages(harvest, codes);
        assert.equal(codes.size, 7);
    });
}

test('開村情報を除き、隣接を既存マス間に限って双方向に再構築する', () => {
    const {villages} = exportMap(cells);
    assert.equal(villages.find(c => c.hex_id === center).neighbors.length, 6);
    for (const row of villages) {
        for (const field of ['name','flag_filename','level','exp','mayor_user_id','center_village_id']) {
            assert.ok(!(field in row));
        }
        assert.equal(row.is_developable, 0);
        assert.equal(row.can_pass, null);
        assert.equal(row.is_territory_eligible, 1);
        assert.equal(row.prefecture_name, '大阪府');
        for (const other of row.neighbors) {
            assert.notEqual(other, row.hex_id);
            assert.ok(villages.find(c => c.hex_id === other).neighbors.includes(row.hex_id));
        }
    }
    assert.deepEqual(exportMap([cells[0]]).villages[0].neighbors, []);
});

test('空・重複・解像度違い・未知の地形や都道府県のデータを出力しない', () => {
    assert.throws(() => exportMap([]));
    assert.throws(() => exportMap([cells[0],cells[0]]));
    for (const changes of [{hex_id:'bad'},{hex_id:latLngToCell(34.7,135.48,9)},{terrain_code:'unknown'},{prefecture_id:99}]) {
        assert.throws(() => exportMap([{...cells[0],...changes}]));
    }
});
