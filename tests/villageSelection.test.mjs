import { strict as assert } from 'node:assert';
import test from 'node:test';
import { gridDisk, gridRing, latLngToCell, polygonToCells } from 'h3-js';
import { addWorldVillageAreas, attachVillageChoices, drawWorldVillageAreas, highlightVillage, villageArea, villageChoice, worldVillageAreas } from '../resources/js/pages/world/map/villageSelection.ts';

const center = latLngToCell(34.699549, 135.486715, 8);
const ring = gridRing(center, 1);
const founding = { hex_id: center, center_hex_id: null, can_found: true };
const village = gridDisk(center, 1).map(hex_id => ({ hex_id, center_hex_id: center, can_found: false }));

// 表示色と選択先が食い違わないことを確認する。中心候補の判定は必ずサーバーの値を使う。
test('既存村は周辺からも入村でき、開村候補だけを光らせ、禁止地と判定前は選択できない', () => {
    for (const cell of village) {
        assert.deepEqual(villageChoice(cell), { center, kind: 'join' });
    }
    assert.deepEqual(villageChoice(founding), { center, kind: 'found' });
    for (const forbidden of [
        { ...founding, can_found: false, is_developable: true },
        { hex_id: center, is_developable: true },
        { ...founding, center_hex_id: 'invalid' },
    ]) {
        // 判定前も含め、選択先のない土地には地形色以外の印をつけない。
        assert.deepEqual(villageChoice(forbidden), { center: null, kind: null });
        assert.equal(villageArea([forbidden], center), undefined);
    }
});

test('緑のもやと光は開村候補だけに重ね、確認中や離脱後は描画とタイマーを残さない', t => {
    // 実際の時間を進めずに静止設定とタブの切り替えを再現する。
    const motion = Object.assign(new EventTarget(), { matches: false });
    const timers = new Set(), layers = new Map(), images = new Set();
    globalThis.window = {
        matchMedia: () => motion,
        setInterval: fn => { timers.add(fn); return fn; },
        clearInterval: fn => timers.delete(fn),
    };
    globalThis.document = new EventTarget();
    t.after(() => { delete globalThis.window; delete globalThis.document; });
    const map = {
        addImage(id) { assert.ok(!images.has(id)); images.add(id); },
        removeImage(id) { images.delete(id); },
        addLayer(layer, before) {
            assert.equal(layer.source, 'registered-hex');
            assert.equal(before, 'hex-fill');
            assert.ok(!layers.has(layer.id));
            layers.set(layer.id, layer);
        },
        getLayer: id => layers.get(id),
        removeLayer: id => layers.delete(id),
        setPaintProperty(id, key, value) { layers.get(id).paint[key] = value; },
    };
    for (let i = 0; i < 2; i++) {
        const clear = attachVillageChoices(map, 'registered-hex');
        const effects = [...layers.values()].filter(layer => layer.paint['fill-pattern'] || layer.paint['line-blur']);
        assert.equal(effects.length, 2);
        for (const layer of effects) assert.deepEqual(layer.filter, ['==', ['get', 'choice'], 'found']);
        assert.equal(images.size, 1);
        assert.equal(timers.size, 1);
        motion.matches = true;
        motion.dispatchEvent(new Event('change'));
        assert.equal(timers.size, 0);
        document.hidden = true;
        motion.matches = false;
        motion.dispatchEvent(new Event('change'));
        assert.equal(timers.size, 0);
        document.hidden = false;
        document.dispatchEvent(new Event('visibilitychange'));
        assert.equal(timers.size, 1);
        clear();
        assert.equal(timers.size + layers.size + images.size, 0);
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

test('通常マップは隣り合う村を別々に囲み、各村の中央だけを金色にする', () => {
    // 周囲同士が接する2村を混ぜて返しても、境界に隣村や空き地が紛れ込まない。
    const other = gridRing(center, 3)[0];
    const second = gridDisk(other, 1).map(hex_id => ({ hex_id, center_hex_id: other }));
    const cells = village.flatMap((cell, index) => [cell, second[index]]).reverse();
    const { features } = worldVillageAreas([...cells, { hex_id: gridRing(center, 4)[2] }]);
    assert.equal(features.length, 4);
    const footprints = features.filter(f => !f.properties.center);
    const cores = features.filter(f => f.properties.center);
    for (const id of [center, other]) {
        const area = footprints.find(f => polygonToCells(f.geometry.coordinates[0], 8, true).includes(id));
        assert.equal(area.geometry.coordinates.length, 1);
        assert.deepEqual(polygonToCells(area.geometry.coordinates[0], 8, true).sort(), gridDisk(id, 1).sort());
        assert.ok(cores.some(f => polygonToCells(f.geometry.coordinates, 8, true)[0] === id));
    }
});

test('通常マップは同じレイヤーを更新し、旧村は中心だけ、村のない範囲は空にする', () => {
    const sources = new Map(), layers = [];
    const map = {
        addSource(id, source) { sources.set(id, { ...source, setData(data) { this.data = data; } }); },
        getSource: id => sources.get(id),
        addLayer(layer, before) {
            assert.equal(before, 'fairy-destinations');
            assert.ok(sources.has(layer.source));
            layers.push(layer);
        },
    };
    addWorldVillageAreas(map, 'fairy-destinations');
    const source = sources.get(layers[0].source);
    drawWorldVillageAreas(map, village);
    assert.equal(source.data.features.length, 2);
    drawWorldVillageAreas(map, [{ hex_id: center, center_hex_id: center }]);
    assert.deepEqual(source.data.features.map(f => f.properties.center), [true]);
    drawWorldVillageAreas(map, [founding, { hex_id: ring[0] }]);
    assert.deepEqual(source.data.features, []);
    assert.equal(sources.size, 1);
    assert.deepEqual(layers.map(layer => layer.type), ['fill', 'line', 'line']);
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
