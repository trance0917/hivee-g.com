import { cellToLatLng } from 'h3-js';
import { MercatorCoordinate } from 'maplibre-gl';
import type { CustomLayerInterface, Map as MapLibreMap } from 'maplibre-gl';
import {
    AnimationMixer, Box3, Camera, DirectionalLight, Group, HemisphereLight, Matrix4, Mesh, Scene,
    SkinnedMesh, Texture, Vector3, WebGLRenderer, type Object3D,
} from 'three';
import { GLTFLoader } from 'three/addons/loaders/GLTFLoader.js';
import { MeshoptDecoder } from 'three/addons/libs/meshopt_decoder.module.js';
import { clone } from 'three/addons/utils/SkeletonUtils.js';
import { createVillageCrystals } from './villageCrystals';
import { createSpiritTreeModels } from './spiritTreeModels';
import type { SpiritTree } from './spiritTreeModels';
import { readSpiritTreeGrowth, type SpiritTreeGrowth } from './spiritTreeGrowth';
import { makeTravelTrack, sampleTravelTrack, type TravelTrack } from './characterTravelTrack';
import type { MapCharacter } from './mapCharacters';
import { createFairyActivityPopup, type FairyHit } from './fairyActivityPopup';
import { MODEL_TILT_RADIANS } from './modelView';
import { createBossModels } from './bossModels';
import type { BossMarker } from './bossPins';

// 同名のGLBを差し替えたとき、妖精と村人のブラウザキャッシュを一緒に更新する。
const CHARACTER_MODEL_VERSION = 4;
const villagerUrl = `/assets/images/characters/map-villager-girl.glb?v=${CHARACTER_MODEL_VERSION}`;
const modelUrls: Readonly<Record<number, string | undefined>> = {
    0: villagerUrl,
    1: `/assets/images/characters/map-hunter-elf.glb?v=${CHARACTER_MODEL_VERSION}`,
    2: `/assets/images/characters/map-gatherer-elf.glb?v=${CHARACTER_MODEL_VERSION}`,
};
const MODEL_SIZE_METERS = 300;
const WALKING_SCALE = 1.8;
const PREPARING_SCALE = 1.3;
const EAST_OFFSET_METERS = 235;
const SOUTH_OFFSET_METERS = 205;
const GROUP_SPREAD_METERS = 400;
const TREE_MIN_ZOOM = 11;

type Motion = 'idle' | 'walk' | 'ready' | 'harvest';
type Placement = { fairy: MapCharacter; model: Group; head: Object3D | undefined; transform: Matrix4;
    track: TravelTrack | null; motion: ReturnType<typeof createCharacterMotion> };

/** 地図座標と向きは経路側で管理し、関節だけを個体ごとのミキサーで動かす。 */
function createCharacterMotion(model: Group) {
    const idle = model.animations.find(clip => clip.name === 'idle');
    const walk = model.animations.find(clip => clip.name === 'walk');
    // 村人のGLBには待機しかない。左右の脚と反対側の腕を交互に振り、後ろ脚の膝を曲げる。
    if (idle && !walk && model.getObjectByName('Villager')) {
        const joints = ['LThigh', 'RThigh', 'LShin', 'RShin', 'LArm', 'RArm'].map(name => {
            const bone = model.getObjectByName(name)!;
            return {bone, rest: bone.quaternion.clone()};
        });
        const mixer = new AnimationMixer(model);
        mixer.clipAction(idle).play();
        let time = 0;
        return {
            update(next: Motion, delta: number) {
                mixer.update(delta);
                time += delta * 8;
                const stride = next === 'walk' ? Math.sin(time) : 0;
                joints.forEach(({bone, rest}, i) => {
                    const swing = i % 2 ? -stride : stride;
                    bone.quaternion.copy(rest);
                    bone.rotateX(i < 2 ? swing * 0.51 : i < 4 ? Math.max(0, -swing) * 0.64 : -swing * 0.38);
                });
            },
            dispose() { mixer.stopAllAction(); mixer.uncacheRoot(model); },
        };
    }
    if (!idle || !walk) return null;
    const mixer = new AnimationMixer(model);
    const actions = {idle: mixer.clipAction(idle), walk: mixer.clipAction(walk),
        ready: mixer.clipAction(model.animations.find(c => c.name === 'hand-up') ?? idle),
        harvest: mixer.clipAction(model.animations.find(c => c.name === 'pick-up') ?? idle)};
    let active: Motion = 'idle';
    actions[active].play();
    return {
        update(next: Motion, delta: number) {
            if (next !== active) {
                actions[next].reset().play().crossFadeFrom(actions[active], 0.16, false);
                active = next;
            }
            mixer.update(delta);
        },
        dispose() {
            mixer.stopAllAction();
            mixer.uncacheRoot(model);
        },
    };
}

function cellPosition(hex: string, east = 0, south = 0) {
    const [lat, lng] = cellToLatLng(hex);
    const center = MercatorCoordinate.fromLngLat([lng, lat]);
    const meter = center.meterInMercatorCoordinateUnits();
    return { hex, x: center.x + east * meter, y: center.y + south * meter, meter };
}

function stationedPosition(hex: string, residents: MapCharacter[], character: MapCharacter) {
    if (character.activity?.phase === 'transferring') return cellPosition(hex, -95, 280);
    const index = residents.indexOf(character);
    // 精霊樹用の中央を空け、1体目は南東に置く。追加の妖精はセル内で北へ並べる。
    const east = EAST_OFFSET_METERS + (index % 2) * 100;
    const spacing = GROUP_SPREAD_METERS / Math.max(2, residents.length - 1);
    return cellPosition(hex, east, SOUTH_OFFSET_METERS - index * spacing);
}

// ボスの手前に最大4体ずつ並べ、往復とも同じ立ち位置に接続する。
function bossPosition(boss: NonNullable<MapCharacter['boss']>) {
    const row = Math.floor(boss.index / 4);
    const count = Math.min(4, boss.count - row * 4);
    return cellPosition(boss.target, (boss.index % 4 - (count - 1) / 2) * 195, 235 + row * 155);
}

/** GLBごとに原点と縮尺が異なるため、底面の中心を地面にそろえる。 */
function fitModelToCell(model: Group): Group {
    const bounds = new Box3().setFromObject(model);
    const size = bounds.getSize(new Vector3());

    // 斜め上から顔が見えるように上向きにし、傾けた後の底面を地面に合わせる。
    const pose = new Group();
    pose.add(model);
    pose.rotation.x = MODEL_TILT_RADIANS;
    const posedBounds = new Box3().setFromObject(pose);
    const center = posedBounds.getCenter(new Vector3());
    pose.position.set(-center.x, -posedBounds.min.y, -center.z);

    const fitted = new Group();
    fitted.add(pose);
    fitted.scale.setScalar(MODEL_SIZE_METERS / Math.max(size.x, size.y, size.z));
    return fitted;
}

function disposeModel(model: Group, sharedAssets: boolean): void {
    model.traverse((object) => {
        if (object instanceof SkinnedMesh) object.skeleton.dispose();
        if (!sharedAssets || !(object instanceof Mesh)) return;
        object.geometry.dispose();
        const materials = Array.isArray(object.material) ? object.material : [object.material];
        for (const material of materials) {
            for (const value of Object.values(material)) {
                if (value instanceof Texture) value.dispose();
            }
            material.dispose();
        }
    });
}

/** MapLibreと同じWebGLコンテキストを使い、静止モデルは地図の再描画時だけ描く。 */
export function createWorldModelLayer(map: MapLibreMap, {
    growth = readSpiritTreeGrowth(), treeMinZoom = TREE_MIN_ZOOM, clock = Date.now, bossMarkers = new Map<number, BossMarker>(),
}: { growth?: SpiritTreeGrowth; treeMinZoom?: number; clock?: () => number; bossMarkers?: Map<number, BossMarker> } = {}): CustomLayerInterface & {
    setCharacters: (characters: MapCharacter[]) => void;
    setHomeVillage: (hex: string | null) => void;
    setTrees: (trees: SpiritTree[], heights?: ReadonlyMap<string, number>) => void;
    setCrystalHexes: (hexes: string[]) => void;
    pulseTree: (hexId: string) => void;
    hopFairy: (id: number) => void;
    showFairyInfo: (id: number) => void;
    fairyAt: (point: { x: number; y: number }) => FairyHit | undefined;
    inspectFairies: (point: { x: number; y: number }) => boolean;
    closeFairyInfo: () => void;
} {
    const loader = new GLTFLoader().setMeshoptDecoder(MeshoptDecoder);
    const controller = new AbortController();
    const assets = new Map<string, Group>();
    const charactersByUrl = new Map<string, Group>();
    const requested = new Set<string>();
    const placements: Placement[] = [];
    const hits: FairyHit[] = [];
    const popup = createFairyActivityPopup(map.getContainer());
    const projectedHead = new Vector3(), projectedFeet = new Vector3();
    const scene = new Scene();
    const camera = new Camera();
    const projection = new Matrix4();
    const upright = new Matrix4().makeRotationX(Math.PI / 2);
    const scale = new Vector3();
    const light = new DirectionalLight(0xfff0dc, 2);
    light.position.set(-1, 3, 2);
    const faceLight = new DirectionalLight(0xfff9f2, 1.3);
    scene.add(new HemisphereLight(0xfff8ec, 0xa69e92, 2), light, faceLight);
    const trees = createSpiritTreeModels((url, onLoad) => { void loadModel(url, onLoad); }, () => map.triggerRepaint(), growth);
    const crystals = createVillageCrystals(map, trees.origin, (url, ready) => { void loadModel(url, ready); });
    // ボスも精霊樹と同じ原点で描き、前後関係を画素ごとの深度判定に任せる。
    const bosses = createBossModels(map, bossMarkers, trees.origin, (url, ready) => { void loadModel(url, ready); });
    scene.add(trees.group, crystals.group, bosses.group);
    let homeHex: string | null = null;
    let heights: ReadonlyMap<string, number> = new Map();
    let homeTransform: Matrix4 | undefined;
    let villager: Group | undefined;
    let villagerMixer: AnimationMixer | undefined;
    let renderer: WebGLRenderer | undefined;
    let characters: MapCharacter[] = [];
    let lastPositions = '';
    let previousFrame = performance.now();
    let hop: { id: number; start: number } | null = null;
    const hopTranslation = new Matrix4();
    let idleTimer: ReturnType<typeof setTimeout> | undefined;

    function clearPlacements(): void {
        for (const { model, motion } of placements) {
            motion?.dispose();
            scene.remove(model);
            // 個体の骨格だけを解放し、メッシュとテクスチャーはGLB単位で共有する。
            disposeModel(model, false);
        }
        placements.length = 0;
    }

    function rebuildPlacements(): void {
        clearPlacements();
        hits.length = 0;
        if (!characters.some(character => character.activity)) popup.close();
        for (const character of characters) {
            const url = modelUrls[character.specialty];
            const source = url ? charactersByUrl.get(url) : undefined;
            if (!source) continue;

            const residents = characters.filter(other => other.hexId === character.hexId);
            const atBoss = character.activity?.phase === 'bossWaiting'
                || (character.activity?.phase === 'bossReturning' && character.trip && character.trip.reverseFrom === undefined);
            const origin = character.boss && atBoss && character.hexId === character.boss.target
                ? bossPosition(character.boss) : stationedPosition(character.hexId, residents, character);
            const meter = origin.meter * (character.activity?.phase === 'waiting' ? PREPARING_SCALE : 1);
            const transform = new Matrix4().makeTranslation(origin.x, origin.y, 0)
                .scale(scale.set(meter, -meter, meter)).multiply(upright);
            let track: TravelTrack | null = null;
            const trip = character.trip;
            if (trip) {
                const destination = trip.path[trip.path.length - 1];
                // 終点も到着時の駐屯位置にそろえ、初期データが更新された瞬間の位置飛びを防ぐ。
                const atArrival = characters.filter(other => {
                    const otherTrip = other.trip;
                    const hex = otherTrip && otherTrip.end <= trip.end ? otherTrip.path.at(-1) : other.hexId;
                    return hex === destination;
                });
                const goal = character.boss && !atBoss && destination === character.boss.target
                    ? bossPosition(character.boss) : stationedPosition(destination, atArrival, character);
                // 同じ道を同時に歩く討伐隊を少し横にずらし、後ろの妖精が完全に隠れないようにする。
                const party = character.boss;
                const lane = party ? (party.index - (party.count - 1) / 2) * Math.min(290, 720 / Math.max(1, party.count - 1)) : 0;
                const points = [origin, ...trip.path.slice(1, -1).map(hex => cellPosition(hex, lane)), goal];
                // 速度補正済みの経路では地形ごとの時間配分で歩かせる。
                track = makeTravelTrack(points, trip.start, trip.end, trip.reverseFrom, trip.offsets);
            }
            const model = clone(source);
            model.visible = false;
            scene.add(model);
            placements.push({ fairy: character, model, head: model.getObjectByName('Head'), transform, track, motion: createCharacterMotion(model) });
        }
        map.triggerRepaint();
    }

    async function loadModel(url: string, onLoad: (model: Group) => void): Promise<void> {
        if (requested.has(url)) return;
        requested.add(url);
        try {
            const response = await fetch(url, { signal: controller.signal });
            if (!response.ok) throw new Error(`GLBの読み込みに失敗しました (${response.status})`);
            const { scene: source, animations } = await loader.parseAsync(await response.arrayBuffer(), '');
            // 妖精の待機・歩行、精霊樹の葉揺れ、ボスの威嚇の各クリップをモデルの描画側に渡す。
            source.animations = animations;
            if (controller.signal.aborted) {
                disposeModel(source, true);
                return;
            }
            assets.set(url, source);
            onLoad(source);
        } catch (error) {
            if (!controller.signal.aborted) console.error('[WorldMap] 3Dモデルを読み込めませんでした', url, error);
        }
    }

    return {
        id: 'world-models',
        type: 'custom',
        renderingMode: '3d',
        onAdd(_map, gl) {
            renderer = new WebGLRenderer({ canvas: map.getCanvas(), context: gl as WebGL2RenderingContext });
            renderer.autoClear = false;
        },
        // 地形が更新されても妖精の骨格や移動アニメーションは作り直さない。
        setTrees(next, elevations = new Map<string, number>()) {
            heights = elevations;
            trees.setTrees(next);
            map.triggerRepaint();
        },
        setCrystalHexes: crystals.setHexes,
        setHomeVillage(hex) {
            if (homeHex === hex) return;
            homeHex = hex;
            homeTransform = undefined;
            if (hex) {
                // 中央の精霊樹、東の妖精、左下のクリスタルから少し離して手前に立つ。
                const {x, y, meter} = cellPosition(hex, -95, 280);
                homeTransform = new Matrix4().makeTranslation(x, y, 0)
                    .scale(new Vector3(meter, -meter, meter)).multiply(upright);
                void loadModel(villagerUrl, source => {
                    villager = fitModelToCell(source);
                    villager.scale.multiplyScalar(1.2);
                    villager.visible = false;
                    // 移籍と待機は同じ読み込み済みモデルを共有し、移動用は関節ごと複製する。
                    villager.animations = source.animations;
                    charactersByUrl.set(villagerUrl, villager);
                    rebuildPlacements();
                    // 村人は移籍しても同じ1体を使い、妖精の移動・タップ判定とは独立して待機する。
                    const idle = source.animations.find(clip => clip.name === 'idle');
                    if (idle) {
                        villagerMixer = new AnimationMixer(source);
                        villagerMixer.clipAction(idle).play();
                    }
                    scene.add(villager);
                    map.triggerRepaint();
                });
            }
            map.triggerRepaint();
        },
        pulseTree(hexId) {
            // 精霊樹が見える倍率だけ、クリックした村の金脈または若葉を動かす。
            if (map.getZoom() >= treeMinZoom) trees.pulseTree(hexId);
        },
        showFairyInfo: id => { popup.show([id]); map.triggerRepaint(); },
        hopFairy(id) {
            if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
            hop = { id, start: performance.now() };
            map.triggerRepaint();
        },
        fairyAt(point) {
            const distance = (h: FairyHit) => Math.hypot(point.x - h.x, point.y - (h.top + h.bottom) / 2);
            return hits.filter(h => Math.abs(point.x - h.x) <= h.radius && point.y >= h.top && point.y <= h.bottom)
                .sort((a, b) => distance(a) - distance(b))[0];
        },
        inspectFairies: point => popup.inspect(point.x, point.y, hits, clock()),
        closeFairyInfo: popup.close,
        setCharacters(next) {
            const positions = JSON.stringify(next);
            if (positions === lastPositions) return;
            lastPositions = positions;
            characters = next;
            for (const { specialty } of next) {
                const url = modelUrls[specialty];
                if (url) void loadModel(url, (source) => {
                    const fitted = fitModelToCell(source);
                    fitted.animations = source.animations;
                    charactersByUrl.set(url, fitted);
                    rebuildPlacements();
                });
            }
            rebuildPlacements();
        },
        render(gl, args) {
            if (!renderer) return;
            const drawTrees = trees.group.children.length > 0 && map.getZoom() >= treeMinZoom;
            const frame = performance.now();
            const hopProgress = hop ? Math.min(1, (frame - hop.start) / 320) : 1;
            if (hopProgress === 1) hop = null;
            const drawCrystals = map.getZoom() >= TREE_MIN_ZOOM && crystals.update(frame, heights);
            projection.fromArray(args.defaultProjectionData.mainMatrix);
            camera.projectionMatrix.multiplyMatrices(projection, trees.transform);
            const drawBosses = bosses.update(frame, heights, camera.projectionMatrix);
            if (!drawTrees && !drawCrystals && !drawBosses && !(homeTransform && villager) && placements.length === 0) return;
            renderer.resetState();
            renderer.setViewport(0, 0, gl.drawingBufferWidth, gl.drawingBufferHeight);
            // 地図を回しても手前が暗くならないよう、正面の補助光だけをカメラに合わせる。
            const lightHeading = -map.getBearing() * Math.PI / 180;
            faceLight.position.set(Math.sin(lightHeading), 0.8, Math.cos(lightHeading));
            const pulsing = drawTrees && trees.updatePulses(frame);
            if (drawTrees || drawCrystals || drawBosses) {
                // 精霊樹は地面に固定し、まとめて描画してから個別に向きを変える妖精を描く。
                trees.group.visible = drawTrees;
                crystals.group.visible = drawCrystals;
                bosses.group.visible = drawBosses;
                renderer.render(scene, camera);
            }
            trees.group.visible = false;
            crystals.group.visible = false;
            bosses.group.visible = false;
            const delta = Math.min((frame - previousFrame) / 1000, 0.12);
            previousFrame = frame;
            let breathing = false;
            if (homeTransform && villager && !characters.some(c => c.activity?.phase === 'transferring')) {
                homeTransform.elements[14] = (homeHex ? heights.get(homeHex) ?? 0 : 0) * homeTransform.elements[0];
                camera.projectionMatrix.multiplyMatrices(projection, homeTransform);
                // 村人と待機中の妖精は精霊樹と同じ地図上の向き（初期表示で左下）に固定する。
                villager.rotation.y = 0;
                villagerMixer?.update(delta);
                villager.visible = true;
                renderer.render(scene, camera);
                // この描画では村人だけが可視。画面外で描画回数が0なら待機用タイマーを起こさない。
                breathing = !!villagerMixer && renderer.info.render.calls > 0;
                villager.visible = false;
            }
            const now = clock();
            const canvas = map.getCanvas();
            const width = canvas.clientWidth, height = canvas.clientHeight;
            hits.length = 0;
            let traveling = false;
            for (const { fairy, model, head, transform, track, motion } of placements) {
                // 移動している間だけ、経路の進行方向を向く。
                let heading = 0;
                let moving = false;
                if (track) {
                    const point = sampleTravelTrack(track, now, heights);
                    const cameraX = (map.getCenter().lng + 180) / 360;
                    // 歩行アニメーションと同じ判定で、足元を基準に妖精だけを拡大する。
                    const modelMeter = point.meter * (point.moving ? WALKING_SCALE : 1);
                    transform.makeTranslation(point.x + Math.round(cameraX - point.x), point.y, point.height * point.meter)
                        .scale(scale.set(modelMeter, -modelMeter, modelMeter)).multiply(upright);
                    if (point.moving) {
                        moving = true;
                        traveling = true;
                        heading = point.heading;
                    }
                } else {
                    // 行列のX軸の縮尺から待機時の拡大を除き、地面の高さは実寸のままにする。
                    const meter = transform.elements[0] / (fairy.activity?.phase === 'waiting' ? PREPARING_SCALE : 1);
                    transform.elements[14] = (heights.get(fairy.hexId) ?? 0) * meter;
                }
                const stage = fairy.activity?.phase;
                const pose = stage === 'waiting' ? 'ready' : stage === 'harvesting' ? 'harvest' : moving ? 'walk' : 'idle';
                motion?.update(pose, delta);
                breathing ||= motion !== null;
                // 緯度経度の平行移動を先にカメラ行列へ合成し、GPU上の丸めによる位置ぶれを防ぐ。
                camera.projectionMatrix.multiplyMatrices(projection, transform);
                if (hop?.id === fairy.id && !fairy.activity && height > 0) {
                    // 真上からの地図でも見えるよう、画面の上方向へ最大12px跳ねる。
                    const lift = 12 * Math.sin(hopProgress * Math.PI);
                    camera.projectionMatrix.premultiply(hopTranslation.makeTranslation(0, 2 * lift / height, 0));
                }
                model.rotation.y = heading;
                model.visible = true;
                renderer.render(scene, camera);
                if (head) {
                    // 頭と足元を描画と同じ行列で投影する。ピッチ、ズーム、ひざをついた高さにも追従する。
                    projectedHead.set(0,0.24,0).applyMatrix4(head.matrixWorld).applyMatrix4(camera.projectionMatrix);
                    projectedFeet.set(0,0,0).applyMatrix4(camera.projectionMatrix);
                    const top = (1 - projectedHead.y) * height / 2, bottom = (1 - projectedFeet.y) * height / 2;
                    const x = (2 + projectedHead.x + projectedFeet.x) * width / 4;
                    const radius = Math.max(9, Math.abs(bottom - top) * 0.40, Math.abs(projectedHead.x - projectedFeet.x) * width / 4 + 4);
                    if (projectedHead.z >= -1 && projectedHead.z <= 1 && x + radius >= 0 && x - radius <= width && bottom >= 0 && top <= height) {
                        hits.push({fairy, x, top: Math.min(top, bottom) - 5, bottom: Math.max(top, bottom) + 4, radius});
                    }
                }
                model.visible = false;
            }
            popup.refresh(hits, now);
            // 金脈や若葉が元に戻ったフレームまで地図を再描画する。
            if (traveling || pulsing || hop || bosses.threatening()) map.triggerRepaint();
            // 駐屯中は呼吸が分かる頻度で描き、地図全体の連続再描画を抑える。
            else if ((breathing || (drawCrystals && crystals.animates()) || (drawBosses && bosses.animates())) && idleTimer === undefined) {
                idleTimer = setTimeout(() => {
                    idleTimer = undefined;
                    map.triggerRepaint();
                }, drawCrystals && crystals.animates() ? 33 : 100);
            }
        },
        onRemove() {
            controller.abort();
            popup.close();
            clearTimeout(idleTimer);
            clearPlacements();
            if (villagerMixer) {
                villagerMixer.stopAllAction();
                villagerMixer.uncacheRoot(villagerMixer.getRoot());
                villagerMixer = undefined;
            }
            if (villager) {
                // 共有のジオメトリと材質は下のassetsループで一度だけ解放する。
                scene.remove(villager);
                villager = undefined;
            }
            bosses.dispose();
            trees.clearInstances();
            crystals.group.clear();
            for (const model of assets.values()) disposeModel(model, true);
            assets.clear();
            charactersByUrl.clear();
            renderer?.dispose();
        },
    };
}
