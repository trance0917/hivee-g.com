import assert from 'node:assert/strict';
import test from 'node:test';
import { registerHooks } from 'node:module';
import { cellToBoundary, cellToLatLng, gridRing, latLngToCell } from 'h3-js';

// Viteで省略しているローカルの拡張子だけ、Nodeのテスト中に補う。
const loader = registerHooks({
    resolve(specifier, context, next) {
        return next(specifier === './cellRing' ? './cellRing.ts' : specifier, context);
    },
});
const { attachVillageHighlights } = await import('../resources/js/pages/world/map/villageHighlightLayer.ts');
loader.deregister();

const home = latLngToCell(34.70, 135.49, 8);
const [stay, target] = gridRing(home, 1);

function setup(t) {
    // 地図とブラウザの境界だけを模擬し、H3から作った実際のGeoJSONを検査する。
    const motion = Object.assign(new EventTarget(), { matches: true });
    globalThis.window = { matchMedia: () => motion, clearInterval };
    globalThis.document = new EventTarget();
    const updates = [];
    const layers = [];
    const highlights = attachVillageHighlights({
        addSource() {},
        addLayer: (layer, before) => layers.push([layer.id, before]),
        getSource: () => ({ setData: data => updates.push(data.features) }),
        setPaintProperty() {},
    });
    t.after(() => {
        highlights.dispose();
        delete globalThis.window;
        delete globalThis.document;
    });
    return { updates, layers, update: highlights.update };
}

function rgba(feature) {
    return feature.properties.color.slice(5, -1).split(',').map(Number);
}

test('所属村の外側にだけ連続した光を広げ、縁から離れるほど薄くする', t => {
    const { update, updates, layers } = setup(t);
    update(home, [], []);
    assert.deepEqual(layers[0], ['village-highlight', 'hex-fill']);
    const [lat, lng] = cellToLatLng(home);
    const radius = ([[x, y]]) => Math.hypot(x - lng, y - lat);
    const features = updates[0];
    // 中心の塗り以外は外周と逆向きの穴を持つ。隣接する輪の間に隙間を作らない。
    const boundary = radius(cellToBoundary(home, true));
    const edge = features.find(feature => Math.abs(radius(feature.geometry.coordinates[0]) - boundary) < 1e-12);
    assert.ok(edge);
    const outside = features.slice(0, features.indexOf(edge));
    assert.ok(outside.length > 1);
    let previous = edge.geometry.coordinates[0];
    let lastOpacity = 1;
    for (const feature of outside) {
        const [outer, hole] = feature.geometry.coordinates;
        assert.deepEqual(outer.at(-1), outer[0]);
        assert.deepEqual(hole.toReversed(), previous);
        assert.ok(radius(outer) > radius(previous));
        const [r, g, b, a] = rgba(feature);
        assert.ok(g > b && g > r && a > 0 && a < lastOpacity);
        previous = outer;
        lastOpacity = a;
    }
    assert.ok(lastOpacity < 0.01);
    assert.ok(radius(previous) < radius(edge.geometry.coordinates[0]) * 1.3);
});

test('同じ村に複数の妖精がいても発光を重ねず、駐屯地と移動先を区別する', t => {
    const { update, updates } = setup(t);
    update(home, [home], []);
    const [both] = updates;
    assert.ok(rgba(both[0])[1] > rgba(both[0])[2]); // 所属村の外縁は緑。
    assert.ok(rgba(both.at(-1))[2] > rgba(both.at(-1))[1]); // 駐屯中の中心は青。
    update(home, [home, home, 'invalid'], []);
    assert.equal(updates.length, 1);
    update(home, [stay, stay], [target, target]);
    assert.equal(updates[1].length, both.length * 2 + 1);
    assert.deepEqual(updates[1].at(-1).properties, { destination: true });
    update(null, [stay], []);
    assert.ok(rgba(updates[2][0])[2] > rgba(updates[2][0])[1]);
    update(null, [], []);
    assert.deepEqual(updates[3], []);
});
