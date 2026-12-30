import assert from 'node:assert/strict';
import test from 'node:test';
import {readFileSync} from 'node:fs';
import {AnimationMixer, Matrix4, Vector3} from 'three';
import {GLTFLoader} from 'three/addons/loaders/GLTFLoader.js';
import {bossGroundOffset, prepareBossModel} from '../resources/js/pages/world/map/modelView.ts';
import {bossAssetUrl} from '../resources/js/pages/world/bossAssets.ts';

// 本番と同じGLTFLoaderで各ファイルを単独で開く。差し替えによる立ち位置のずれや翼・斧の不自然な飛び出しも検出する。
// 永続コードのまま取得したときに、対応する妖怪の名前で両方の素材を選ぶ。
for (const [code, name] of Object.entries({tomori:'koromodako', shio:'sazae-oni', gonta:'yamawaro', yuki:'karasu-tengu'})) {
    test(name + ' のGLBは1MB以内で装飾によらずマス中央で待機・威嚇できる', async () => {
        // 討伐詳細と地図にそれぞれ同じコードの妖怪素材がそろっていることも確認する。
        const asset = extension => {
            const path = bossAssetUrl(code, extension);
            assert.equal(path, `/assets/images/bosses/${name}.${extension}`);
            return readFileSync(new URL('../public' + path, import.meta.url));
        };
        const art = asset('webp');
        assert.equal(art.toString("ascii", 8, 12), "WEBP");
        const bytes = asset('glb');
        assert.ok(bytes.length <= 1_000_000);
        const {scene, animations} = await new GLTFLoader().parseAsync(
            bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.byteLength), ''
        );
        // 初期の左下向きに加え、真上、斧が最も高くなるとき、左右・背面、最大ピッチでも確かめる。
        scene.animations = animations;
        const {pose, width, center, outline} = prepareBossModel(scene);
        // 武器を含む横幅の中点にオフセットしない。傾きを加えた後も体の軸はX=0。
        assert.equal(pose.position.x, 0);
        assert.equal(center.x, 0);
        assert.ok(outline.length > 0 && outline.every(p => Number.isFinite(p.length())));
        const feet = scene.getObjectByName('Root').children.filter(o => o.isMesh);
        if (feet.length) {
            let bottom = Infinity;
            for (const part of feet) {
                const v = part.geometry.attributes.position;
                for (let i = 0; i < v.count; ++i) {
                    bottom = Math.min(bottom, new Vector3().fromBufferAttribute(v, i).applyMatrix4(part.matrixWorld).y);
                }
            }
            assert.ok(Math.abs(bottom) < 1e-6, '討伐隊の前で脚が地面から浮いている');
        }
        for (const pitch of [0, 35, 60]) for (const bearing of [-15, 0, 90, -90, 180]) {
            const view = new Matrix4().makeRotationX((90 - pitch) * Math.PI / 180)
                .multiply(new Matrix4().makeRotationY(bearing * Math.PI / 180));
            const offset = bossGroundOffset(center, width, view, new Vector3());
            assert.equal(offset.y, 0);
            assert.ok(offset.length() <= width * 0.42 + 1e-6);
            if (pitch === 35 && bearing === -15) {
                const front = new Vector3(0, 0, 1).transformDirection(pose.matrixWorld).transformDirection(view);
                assert.ok(front.x < 0 && front.y < 0);
            }
            if (pitch <= 35) {
                const projected = center.clone().add(offset).applyMatrix4(view);
                assert.ok(Math.hypot(projected.x, projected.y) < 1e-6, '胴体がマス中心からずれている');
            }
        }
        const mixer = new AnimationMixer(pose);
        const point = new Vector3();
        for (const name of ['Idle', 'Threat']) {
            const clip = animations.find(c => c.name === name);
            assert.ok(clip?.duration > 0 && clip.validate());
            const action = mixer.clipAction(clip).play();
            // 足を接地したまま上半身だけ動く場合も、メッシュの姿勢変化で判定する。
            const initial = new Map();
            let moved = false;
            for (let step = 0; step < 32; ++step) {
                mixer.setTime(step / 32 * clip.duration);
                pose.updateMatrixWorld(true);
                let extent = 0;
                scene.traverse(mesh => {
                    if (!mesh.isMesh) return;
                    if (step === 0) initial.set(mesh, mesh.matrixWorld.clone());
                    else if (!mesh.matrixWorld.equals(initial.get(mesh))) moved = true;
                    const vertices = mesh.geometry.getAttribute('position');
                    // キャンバスの切り抜きは廃止したので、立ち姿の中心からの最大半径で検査する。
                    for (let i = 0; i < vertices.count; ++i) {
                        point.fromBufferAttribute(vertices, i).applyMatrix4(mesh.matrixWorld);
                        extent = Math.max(extent, point.distanceTo(center) / width);
                    }
                });
                assert.ok(extent > 0 && extent < 0.8, `${name} frame ${step} exceeds the pin`);
            }
            assert.ok(moved, name + ' が静止している');
            action.stop();
        }
    });
}
