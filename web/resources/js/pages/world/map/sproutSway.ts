import { Mesh, type AnimationClip, type InstancedMesh, type Interpolant } from 'three';

type SproutTarget = {
    batch: InstancedMesh;
    index: number;
    pose: Mesh;
    curve: Interpolant;
    duration: number;
};

/** GLBの葉揺れをサンプリングし、選んだマスのインスタンスだけに変形量を書き込む。 */
export function createSproutSway() {
    const targets = new Map<string, SproutTarget>();
    const playing = new Map<string, { start: number; previous?: number[] }>();

    function bind(mesh: Mesh, clip: AnimationClip, batch: InstancedMesh, cells: { hexId: string }[]) {
        const track = clip.tracks.find(t => t.name === mesh.name + '.morphTargetInfluences');
        if (!track || !mesh.morphTargetInfluences) return;

        // GLBの静止姿勢は共有したまま、再生用に重みだけを持つ作業メッシュを用意する。
        const pose = new Mesh(mesh.geometry, mesh.material);
        const curve = track.createInterpolant();
        cells.forEach(({ hexId }, index) => {
            batch.setMorphAt(index, mesh);
            targets.set(hexId, { batch, index, pose, curve, duration: clip.duration });
        });
        if (batch.morphTexture) batch.morphTexture.needsUpdate = true;
    }

    function start(hexId: string) {
        const target = targets.get(hexId);
        if (!target) return false;
        let previous: number[] | undefined;
        if (playing.has(hexId)) {
            // 揺れている途中の再タップでは、表示中の姿勢を次の揺れに引き継ぐ。
            target.batch.getMorphAt(target.index, target.pose);
            previous = target.pose.morphTargetInfluences?.slice();
        }
        playing.set(hexId, { start: performance.now(), previous });
        return true;
    }

    function update(now: number) {
        for (const [hexId, motion] of playing) {
            const target = targets.get(hexId);
            if (!target) {
                playing.delete(hexId);
                continue;
            }
            const elapsed = Math.max(0, (now - motion.start) / 1000);
            const values = target.curve.evaluate(Math.min(elapsed, target.duration));
            const weights = target.pose.morphTargetInfluences!;
            // 再タップ直後の0.2秒だけ滑らかに補間。最後はクリップの静止姿勢まで書き戻す。
            const t = Math.min(elapsed / 0.2, 1);
            const blend = t * t * (3 - 2 * t);
            for (let i = 0; i < weights.length; i++) {
                const from = motion.previous?.[i] ?? values[i];
                weights[i] = from + (values[i] - from) * blend;
            }
            target.batch.setMorphAt(target.index, target.pose);
            target.batch.morphTexture!.needsUpdate = true;
            if (elapsed >= target.duration) playing.delete(hexId);
        }
        return playing.size > 0;
    }

    // 表示範囲の再構築時は座標との対応だけを張り直し、残っている村の再生時刻を保つ。
    function clearTargets() { targets.clear(); }
    function clear() { targets.clear(); playing.clear(); }
    return { bind, start, update, clearTargets, clear };
}
