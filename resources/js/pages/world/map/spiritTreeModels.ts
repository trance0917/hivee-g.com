import { cellToLatLng, cellToParent, getResolution } from 'h3-js';
import { MercatorCoordinate } from 'maplibre-gl';
import { Box3, Group, InstancedMesh, Matrix4, Mesh, Vector3 } from 'three';
import { MAP_CENTER } from './config';

// 段階ごとに、モデルの縦・横・奥行きのうち最も長い辺を地図上の何mにするか指定する。
const treeModels = [
    { minLevel: 10, url: '/assets/images/trees/stage-4.glb', maxSizeMeters: 600 },
    { minLevel: 5, url: '/assets/images/trees/stage-3.glb', maxSizeMeters: 500 },
    { minLevel: 3, url: '/assets/images/trees/stage-2.glb', maxSizeMeters: 350 },
    { minLevel: 1, url: '/assets/images/trees/stage-1.glb', maxSizeMeters: 200 },
];

export type SpiritTree = { hexId: string; level: number };
type LoadModel = (url: string, onLoad: (model: Group) => void) => void;

/** 精霊樹は同じGLBを共有し、段階と近隣のH3セル単位でまとめて描く。 */
export function createSpiritTreeModels(loadModel: LoadModel, repaint: () => void) {
    const group = new Group();
    const origin = MercatorCoordinate.fromLngLat(MAP_CENTER);
    const meter = origin.meterInMercatorCoordinateUnits();
    const transform = new Matrix4().makeTranslation(origin.x, origin.y, 0)
        .scale(new Vector3(meter, -meter, meter))
        .multiply(new Matrix4().makeRotationX(Math.PI / 2));
    const models = new Map<string, Group>();
    const instances: InstancedMesh[] = [];
    let treesByStage = new Map<string, string[]>();
    let lastStages = '';

    function clearInstances() {
        for (const instance of instances) {
            group.remove(instance);
            instance.dispose();
        }
        instances.length = 0;
    }

    function rebuildInstances() {
        clearInstances();
        for (const { url, maxSizeMeters } of treeModels) {
            const source = models.get(url);
            const hexes = treesByStage.get(url);
            if (!source || !hexes?.length) continue;

            const bounds = new Box3().setFromObject(source);
            const center = bounds.getCenter(new Vector3());
            const dimensions = bounds.getSize(new Vector3());
            const modelScale = maxSizeMeters / Math.max(dimensions.x, dimensions.y, dimensions.z);
            const alignGround = new Matrix4().makeTranslation(-center.x, -bounds.min.y, -center.z);
            const chunks = new Map<string, Matrix4[]>();

            for (const hexId of hexes) {
                const [lat, lng] = cellToLatLng(hexId);
                const point = MercatorCoordinate.fromLngLat([lng, lat]);
                const scale = modelScale * point.meterInMercatorCoordinateUnits() / meter;
                const matrix = new Matrix4().makeTranslation((point.x - origin.x) / meter, 0, (point.y - origin.y) / meter)
                    .scale(new Vector3(scale, scale, scale))
                    .multiply(alignGround);
                // 遠くの村は地域単位でカリングできるよう、近い木同士をまとめる。
                const area = cellToParent(hexId, Math.min(6, getResolution(hexId)));
                const matrices = chunks.get(area) ?? [];
                matrices.push(matrix);
                chunks.set(area, matrices);
            }

            const instanceMatrix = new Matrix4();
            source.traverse((mesh) => {
                if (!(mesh instanceof Mesh)) return;
                for (const matrices of chunks.values()) {
                    const instancesOfMesh = new InstancedMesh(mesh.geometry, mesh.material, matrices.length);
                    matrices.forEach((matrix, index) => {
                        instancesOfMesh.setMatrixAt(index, instanceMatrix.multiplyMatrices(matrix, mesh.matrixWorld));
                    });
                    instancesOfMesh.instanceMatrix.needsUpdate = true;
                    instancesOfMesh.computeBoundingSphere();
                    group.add(instancesOfMesh);
                    instances.push(instancesOfMesh);
                }
            });
        }
        repaint();
    }

    function setTrees(trees: SpiritTree[]) {
        const next = new Map<string, string[]>();
        for (const { hexId, level } of trees) {
            // 現時点の表示上限はステージ2。追加モデルは開始レベルの高い順に定義する。
            const stage = treeModels.find(({ minLevel }) => level >= minLevel);
            if (!stage) continue;
            const hexes = next.get(stage.url) ?? [];
            hexes.push(hexId);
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

    return { group, transform, setTrees, clearInstances };
}
