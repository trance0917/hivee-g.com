import { cellToLatLng, cellToParent, getResolution } from 'h3-js';
import { MercatorCoordinate } from 'maplibre-gl';
import { AdditiveBlending, Box3, Group, InstancedMesh, Matrix4, Mesh, MeshBasicMaterial, Vector3 } from 'three';
import { MAP_CENTER } from './config';
import { createSproutSway } from './sproutSway';
import { treeAtLevel, type SpiritTreeGrowth } from './spiritTreeGrowth';

// 設定画面の比較用サンプルは平面上に置き、ワールドだけマスの標高を渡す。
export type SpiritTree = { hexId: string; level: number; height?: number };
type LoadModel = (url: string, onLoad: (model: Group) => void) => void;

// 種のGLB内で金脈にだけ使う材質。最初の光の頂点から、次の頂点までを一拍とする。
const SEED_VEIN_MATERIAL = 'Honey-gold cambium';
const PULSE_RISE_MS = 200;
const PULSE_BEAT_MS = 2000;
const PULSE_FADE_MS = 600;
const PULSE_FADE_START_MS = PULSE_RISE_MS + PULSE_BEAT_MS;
// 加算合成は金地の明部で飽和する。地図上で発光分が約半分に見える不透明度。
const PULSE_TROUGH_OPACITY = 0.24;
type SeedPulse = {
    glow: Mesh<InstancedMesh['geometry'], MeshBasicMaterial>;
    started: number;
    from: number;
};

/** 精霊樹は同じGLBを共有し、段階と近隣のH3セル単位でまとめて描く。 */
export function createSpiritTreeModels(loadModel: LoadModel, repaint: () => void, growth: SpiritTreeGrowth) {
    const group = new Group();
    const origin = MercatorCoordinate.fromLngLat(MAP_CENTER);
    const meter = origin.meterInMercatorCoordinateUnits();
    const transform = new Matrix4().makeTranslation(origin.x, origin.y, 0)
        .scale(new Vector3(meter, -meter, meter))
        .multiply(new Matrix4().makeRotationX(Math.PI / 2));
    const models = new Map<string, Group>();
    const instances: InstancedMesh[] = [];
    const veinLocations = new Map<string, { instance: InstancedMesh; index: number }>();
    const pulses = new Map<string, SeedPulse>();
    const sproutSway = createSproutSway();
    // 同じGLBを使う村でも、インスタンスごとに異なる大きさを指定できる。
    type TreeInstance = { hexId: string; maxSizeMeters: number; height: number };
    let treesByStage = new Map<string, TreeInstance[]>();
    let lastStages = '';

    function clearBatches() {
        for (const instance of instances) {
            group.remove(instance);
            instance.dispose();
        }
        instances.length = 0;
        veinLocations.clear();
        sproutSway.clearTargets();
    }

    function endPulse(hexId: string, { glow }: SeedPulse): void {
        group.remove(glow);
        // ジオメトリはGLBと共有するため、クリック用に作成した材質だけを解放する。
        glow.material.dispose();
        pulses.delete(hexId);
    }

    function pulseTree(hexId: string): void {
        // 芽が出た村は葉揺れ、それ以前の村は種の金脈でクリックに応える。
        if (sproutSway.start(hexId)) {
            repaint();
            return;
        }
        const target = veinLocations.get(hexId);
        if (!target) return;
        const previous = pulses.get(hexId);
        if (previous) {
            // 連打時も現在の明るさを引き継ぎ、暗く点滅するのを防ぐ。
            previous.from = previous.glow.material.opacity;
            previous.started = performance.now() - (previous.from === 1 ? PULSE_RISE_MS : 0);
        } else {
            // 選択した村と同じ行列にだけ金脈を重ね、同じ材質の隣村には影響させない。
            const glow = new Mesh(target.instance.geometry, new MeshBasicMaterial({
                color: 0xffdc89, blending: AdditiveBlending, transparent: true, opacity: 0,
                depthWrite: false, polygonOffset: true, polygonOffsetFactor: -1, polygonOffsetUnits: -1,
                toneMapped: false,
            }));
            glow.matrixAutoUpdate = false;
            target.instance.getMatrixAt(target.index, glow.matrix);
            group.add(glow);
            pulses.set(hexId, { glow, started: performance.now(), from: 0 });
        }
        repaint();
    }

    function updatePulses(now: number): boolean {
        for (const [hexId, pulse] of pulses) {
            const elapsed = Math.max(0, now - pulse.started);
            if (elapsed >= PULSE_FADE_START_MS + PULSE_FADE_MS) {
                endPulse(hexId, pulse);
                continue;
            }
            // 一拍の中央で光を半分まで弱め、前後の頂点へ滑らかにつなぐ。
            if (elapsed >= PULSE_RISE_MS && elapsed < PULSE_FADE_START_MS) {
                const phase = (elapsed - PULSE_RISE_MS) / PULSE_BEAT_MS;
                const beat = (1 + Math.cos(2 * Math.PI * phase)) / 2;
                pulse.glow.material.opacity = PULSE_TROUGH_OPACITY + (1 - PULSE_TROUGH_OPACITY) * beat ** 2;
                continue;
            }
            // なだらかに増光・減光し、暗転時には元の金脈だけを描画する。
            const rising = elapsed < PULSE_RISE_MS;
            const t = rising ? elapsed / PULSE_RISE_MS : (elapsed - PULSE_FADE_START_MS) / PULSE_FADE_MS;
            const eased = t * t * (3 - 2 * t);
            pulse.glow.material.opacity = rising ? pulse.from + (1 - pulse.from) * eased : 1 - eased;
        }
        const swaying = sproutSway.update(now);
        return pulses.size > 0 || swaying;
    }

    function clearInstances(): void {
        clearBatches();
        sproutSway.clear();
        for (const [hexId, pulse] of pulses) endPulse(hexId, pulse);
    }

    function rebuildInstances() {
        clearBatches();
        for (const [url, hexes] of treesByStage) {
            const source = models.get(url);
            if (!source) continue;

            const bounds = new Box3().setFromObject(source);
            const center = bounds.getCenter(new Vector3());
            const dimensions = bounds.getSize(new Vector3());
            const longestSide = Math.max(dimensions.x, dimensions.y, dimensions.z);
            const alignGround = new Matrix4().makeTranslation(-center.x, -bounds.min.y, -center.z);
            const chunks = new Map<string, { hexId: string; matrix: Matrix4 }[]>();

            for (const { hexId, maxSizeMeters, height } of hexes) {
                const [lat, lng] = cellToLatLng(hexId);
                const point = MercatorCoordinate.fromLngLat([lng, lat]);
                const scale = (maxSizeMeters / longestSide) * point.meterInMercatorCoordinateUnits() / meter;
                const matrix = new Matrix4().makeTranslation((point.x - origin.x) / meter, height * point.meterInMercatorCoordinateUnits() / meter, (point.y - origin.y) / meter)
                    .scale(new Vector3(scale, scale, scale))
                    .multiply(alignGround);
                // 遠くの村は地域単位でカリングできるよう、近い木同士をまとめる。
                const area = cellToParent(hexId, Math.min(6, getResolution(hexId)));
                const matrices = chunks.get(area) ?? [];
                matrices.push({ hexId, matrix });
                chunks.set(area, matrices);
            }

            const instanceMatrix = new Matrix4();
            // 発芽と双葉はそれぞれのGLBに収録した揺れを使う。
            const swayClip = source.animations.find(clip => clip.name === 'leaf_sway');
            source.traverse((mesh) => {
                if (!(mesh instanceof Mesh)) return;
                const isSeedVein = mesh.material.name === SEED_VEIN_MATERIAL;
                for (const matrices of chunks.values()) {
                    const instancesOfMesh = new InstancedMesh(mesh.geometry, mesh.material, matrices.length);
                    matrices.forEach(({ hexId, matrix }, index) => {
                        instancesOfMesh.setMatrixAt(index, instanceMatrix.multiplyMatrices(matrix, mesh.matrixWorld));
                        if (isSeedVein) veinLocations.set(hexId, { instance: instancesOfMesh, index });
                    });
                    instancesOfMesh.instanceMatrix.needsUpdate = true;
                    if (swayClip) sproutSway.bind(mesh, swayClip, instancesOfMesh, matrices);
                    instancesOfMesh.computeBoundingSphere();
                    group.add(instancesOfMesh);
                    instances.push(instancesOfMesh);
                }
            });
        }
        // レベル変更や表示範囲更新で種が消えた村の発光も取り除く。
        for (const [hexId, pulse] of pulses) {
            const target = veinLocations.get(hexId);
            if (target) {
                // 発光中に種がレベルアップした場合も、光を新しい大きさに合わせる。
                target.instance.getMatrixAt(target.index, pulse.glow.matrix);
                pulse.glow.matrixWorldNeedsUpdate = true;
            } else {
                endPulse(hexId, pulse);
            }
        }
        // 再構築したインスタンスにも、この時点の葉の姿勢を反映する。
        sproutSway.update(performance.now());
        repaint();
    }

    function setTrees(trees: SpiritTree[]) {
        const next = new Map<string, TreeInstance[]>();
        for (const { hexId, level, height = 0 } of trees) {
            const stage = treeAtLevel(growth, level);
            if (!stage?.url) continue;
            const hexes = next.get(stage.url) ?? [];
            hexes.push({ hexId, maxSizeMeters: stage.meters, height });
            next.set(stage.url, hexes);
        }

        const stages = JSON.stringify([...next]);
        if (stages === lastStages) return;
        lastStages = stages;
        treesByStage = next;
        for (const url of next.keys()) {
            loadModel(url, (model) => {
                models.set(url, model);
                rebuildInstances();
            });
        }
        rebuildInstances();
    }

    return { group, origin, transform, setTrees, pulseTree, updatePulses, clearInstances };
}
