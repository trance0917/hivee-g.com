import assert from 'node:assert/strict';
import test from 'node:test';
import { createTreeSamples } from '../resources/js/settings/spiritTreeSamples.ts';
import { createSpiritTreeGrowth, treeAtLevel } from '../resources/js/pages/world/map/spiritTreeGrowth.ts';

test('全22パターンが別々のセルを持ち、Lv1からLv100まで連続する', () => {
    const growth = createSpiritTreeGrowth([1, 2, 3, 4, 9, 10]);
    const samples = createTreeSamples(growth, 8);
    assert.equal(samples.length, 22);
    assert.equal(new Set(samples.map(s => s.hexId)).size, 22);
    assert.deepEqual(samples.map(s => s.levels), [
        'Lv1', 'Lv2', 'Lv3', 'Lv4', 'Lv5', 'Lv6', 'Lv7', 'Lv8', 'Lv9', 'Lv10',
        'Lv11〜13', 'Lv14〜15', 'Lv16〜20', 'Lv21〜25', 'Lv26〜33', 'Lv34〜40',
        'Lv41〜50', 'Lv51〜60', 'Lv61〜75', 'Lv76〜90', 'Lv91〜95', 'Lv96〜100',
    ]);
    // 姿が切り替わると縦横比が変わり、最長辺は必ずしも増えない。段階内の大小と全22寸法を検証する。
    assert.deepEqual(samples.map(s => s.meters), [
        110, 160, 280, 350, 350, 450, 550, 400, 550, 700, 620, 680,
        700, 760, 780, 840, 860, 920, 940, 1000, 1020, 1200,
    ]);
    assert.ok(samples.every((s, i) => !i || s.stage !== samples[i - 1].stage || s.meters > samples[i - 1].meters));
    assert.ok(samples.every(s => s.modelStage === (s.stage >= 9 ? s.stage : Math.min(s.stage, 4))));
    // 見本に並ぶ最初のレベルだけでなく、途中のレベルでも同じ姿・寸法を保つ。
    for (const [index, sample] of samples.entries()) {
        const nextLevel = samples[index + 1]?.level ?? 101;
        for (let level = sample.level; level < nextLevel; level++) {
            const variant = treeAtLevel(growth, level);
            assert.equal(variant.url, sample.url);
            assert.equal(variant.meters, sample.meters);
        }
    }
});

test('専用GLBが追加されたら姿だけを更新し、代用時も本来の寸法を使う', () => {
    const before = createSpiritTreeGrowth([1, 2, 3, 4]);
    const after = createSpiritTreeGrowth([8, 1, 2, 3, 4]);
    assert.equal(treeAtLevel(before, 8).url, '/assets/images/trees/stage-4.glb');
    for (const level of [41, 50, 51, 60, 100]) {
        assert.equal(treeAtLevel(before, level).modelStage, 4);
        assert.equal(treeAtLevel(after, level).url, '/assets/images/trees/stage-8.glb');
        assert.equal(treeAtLevel(before, level).meters, treeAtLevel(after, level).meters);
    }
    assert.equal(treeAtLevel(createSpiritTreeGrowth([]), 1).url, undefined);
});
