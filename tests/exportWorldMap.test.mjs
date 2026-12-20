import assert from 'node:assert/strict';
import test from 'node:test';
import { latLngToCell, gridDisk } from 'h3-js';
import { mapPayload } from '../database/export-world-map.mjs';

// 本番移行用データには管理設定だけを入れ、プレイヤーが作った村の情報を転送しない。
const center = latLngToCell(34.699549, 135.486715, 8);
const cells = gridDisk(center, 1).map((hex_id, id) => ({
    hex_id, id:id+1, terrain_code:'plain', prefecture_id:27, name:'秘密の村', flag_filename:'private.png',
    center_village_id:1, level:88, exp:50000, mayor_user_id:888, can_pass:null, is_developable:0, is_territory_eligible:1,
}));
const exportMap = rows => mapPayload([{code:'plain',name:'平地'}], rows, [{id:27,name:'大阪府'}]);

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
