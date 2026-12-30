import { Box3, Group, Mesh, Vector3, type Matrix4 } from 'three';

// 妖精・村人・ボス共通。真上から見ても顔が見えるよう、地面に対して20度起こす。
export const MODEL_TILT_RADIANS = -Math.PI / 9;

/** ボスのGLBは胴体の軸がX=0。斧や翼を含む外接箱の中心に寄せると体がずれる。 */
export function prepareBossModel(source: Group) {
    const width = source.userData.width;
    const idle = source.animations.find(clip => clip.name === 'Idle');
    const threat = source.animations.find(clip => clip.name === 'Threat');
    if (!idle || !threat || !Number.isFinite(width) || width <= 0) throw new Error('ボスのモデルを表示できません');

    const pose = new Group();
    pose.add(source);
    pose.rotation.x = MODEL_TILT_RADIANS;
    const bounds = new Box3().setFromObject(pose, true);
    const feet = new Box3();
    // 固定された脚はRoot直下。烏天狗（旧シラハヤテ）の翼や尾が傾きで足より下になっても、脚を基準にする。
    // 衣蛸（旧ヨイカガリ）のように可動の腕で接地する個体は全体の底面と原点を使う。
    for (const part of source.getObjectByName('Root')?.children ?? []) {
        if (part instanceof Mesh) feet.expandByObject(part, true);
    }
    const bottom = feet.isEmpty() ? bounds.min.y : feet.min.y;
    const contact = new Box3();
    const point = new Vector3();
    for (const part of source.getObjectByName('Root')?.children ?? []) {
        if (!(part instanceof Mesh)) continue;
        const vertices = part.geometry.getAttribute('position');
        for (let i = 0; i < vertices.count; i++) {
            point.fromBufferAttribute(vertices, i).applyMatrix4(part.matrixWorld);
            if (point.y <= bottom + width * 0.05) contact.expandByPoint(point);
        }
    }
    pose.position.set(0, -bottom, -contact.getCenter(point).z);
    pose.updateMatrixWorld(true);

    // 待機姿勢の輪郭を一度だけ抽出。威嚇で斧を振り上げてもHPバーと操作範囲は動かさない。
    const directions: Vector3[] = [];
    for (const x of [-1, 0, 1]) for (const y of [-1, 0, 1]) for (const z of [-1, 0, 1]) {
        if (x || y || z) directions.push(new Vector3(x, y, z));
    }
    const outline = directions.map(() => new Vector3());
    const maxima = directions.map(() => -Infinity);
    pose.traverse(part => {
        if (!(part instanceof Mesh)) return;
        const vertices = part.geometry.getAttribute('position');
        for (let i = 0; i < vertices.count; i++) {
            point.fromBufferAttribute(vertices, i).applyMatrix4(part.matrixWorld);
            for (let j = 0; j < directions.length; j++) {
                const d = point.dot(directions[j]);
                if (d > maxima[j]) {
                    maxima[j] = d;
                    outline[j].copy(point);
                }
            }
        }
    });
    const center = new Vector3(0, (bounds.max.y - bottom) / 2, (bounds.min.z + bounds.max.z) / 2 + pose.position.z);
    return { pose, width, center, outline, idle, threat };
}

/** 地面の高さは固定したまま、見下ろす角度による胴体の上ずれだけをマス内で補正する。 */
export function bossGroundOffset(center: Vector3, width: number, projection: Matrix4, out: Vector3) {
    // 画面上の縦軸に対する地面のX・Zと高さYの寄与。地図の移動やズームでは立ち位置を変えない。
    const e = projection.elements;
    const factor = -center.y * e[5] / Math.max(Number.EPSILON, e[1] ** 2 + e[9] ** 2);
    // 標準の俯角35度では4体とも胴体を中央に合わせ、深く傾けたときは足元の移動を抑える。
    return out.set(e[1] * factor, 0, e[9] * factor - center.z).clampLength(0, width * 0.42);
}
