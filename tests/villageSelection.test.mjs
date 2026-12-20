import { strict as assert } from 'node:assert';
import test from 'node:test';
import { gridDisk, gridRing, latLngToCell, polygonToCells } from 'h3-js';
import { highlightVillage, villageArea, villageChoice } from '../resources/js/pages/world/map/villageSelection.ts';

const center = latLngToCell(34.699549, 135.486715, 8);
const ring = gridRing(center, 1);
const founding = { hex_id: center, center_hex_id: null, can_found: true };
const village = gridDisk(center, 1).map(hex_id => ({ hex_id, center_hex_id: center, can_found: false }));

// 表示色と選択先が食い違わないことを確認する。中心候補の判定は必ずサーバーの値を使う。
test('青の周辺からも村の中心へ進み、開村できる中心は薄緑、禁止地と判定前は選択できない', () => {
    for (const cell of village) {
        assert.deepEqual(villageChoice(cell), { center, color: '#468dde' });
    }
    assert.deepEqual(villageChoice(founding), { center, color: '#8ee4a1' });
    for (const forbidden of [
        { ...founding, can_found: false, is_developable: true },
        { hex_id: center, is_developable: true },
        { ...founding, center_hex_id: 'invalid' },
    ]) {
        // 淡いグレーのマスは判定前も含めて選択先を持たない。
        assert.deepEqual(villageChoice(forbidden), { center: null, color: '#c5c9cc' });
        assert.equal(villageArea([forbidden], center), undefined);
    }
});

test('開村と入村は中心と周囲6マスを一続きに囲み、旧村には隣地を追加しない', () => {
    // 隣接した別の村のマスまで外周に入らないよう、面からH3に戻して照合する。
    const other = gridRing(center, 2)[0];
    const adjacent = { hex_id: other, center_hex_id: other, can_found: false };
    const old = village.find(cell => cell.hex_id === center);
    for (const cells of [[founding], [...village, adjacent], [old, adjacent]]) {
        const { outline, data, existing } = villageArea(cells, center);
        assert.equal(outline.length, 1);
        assert.equal(existing, cells[0] !== founding);
        const expected = cells[0] === old && cells.length === 2 ? [center] : [center, ...ring];
        assert.deepEqual(polygonToCells(outline[0], 8, true).sort(), expected.sort());
        assert.deepEqual(polygonToCells(data.features[1].geometry.coordinates, 8, true), [center]);
    }
});

test('確認画面を何度開閉しても発光レイヤーとソースを残さない', () => {
    const sources = new Map(), layers = new Map();
    const map = {
        addSource(id, source) { assert.equal(sources.has(id), false); sources.set(id, source); },
        getSource: id => sources.get(id),
        addLayer(layer) { assert.equal(layers.has(layer.id), false); layers.set(layer.id, layer); },
        removeLayer(id) { layers.delete(id); },
        removeSource(id) { assert.equal(layers.size, 0); sources.delete(id); },
    };
    for (const cells of [[founding], village]) {
        const clear = highlightVillage(map, villageArea(cells, center));
        assert.equal(sources.size, 1);
        assert.equal(layers.size, 3);
        clear();
        assert.equal(sources.size, 0);
    }
});
