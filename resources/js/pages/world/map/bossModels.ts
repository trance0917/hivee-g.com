import { MercatorCoordinate, type Map as WorldMap } from 'maplibre-gl';
import { AnimationMixer, Group, LoopOnce, Matrix4, Vector3 } from 'three';
import { BG_GRID_MIN_ZOOM, MAP_ZOOM } from './config';
import { bossAssetUrl } from '../bossAssets';
import { bossGroundOffset, prepareBossModel } from './modelView';
import type { BossMarker } from './bossPins';

type Template = ReturnType<typeof prepareBossModel>;
type LoadModel = (url: string, ready: (model: Group) => void) => void;

// 初期ズームで従来の1.2倍。地図上の実寸に換算しておけば遠近とズームは精霊樹と同じ投影になる。
const worldPixels = 512 * 2 ** MAP_ZOOM;

function place(row: BossMarker, template: Template, origin: MercatorCoordinate) {
    const point = MercatorCoordinate.fromLngLat(row.marker.getLngLat());
    const meter = origin.meterInMercatorCoordinateUnits();
    const span = 1.2 * Math.min(96, 60 + Math.sqrt(row.pin.max) * 0.34) / worldPixels / meter;
    const model = template.pose.clone();
    const anchor = new Group();
    anchor.position.set((point.x - origin.x) / meter, 0, (point.y - origin.y) / meter);
    const ground = anchor.position.clone();
    anchor.scale.setScalar(span / template.width);
    anchor.add(model);
    const mixer = new AnimationMixer(model);
    const rest = mixer.clipAction(template.idle);
    const attack = mixer.clipAction(template.threat).setLoop(LoopOnce, 1);
    attack.clampWhenFinished = true;
    row.motion = { start: null, duration: template.threat.duration * 1000 };
    row.button.classList.add('world-boss-model');
    const elevation = point.meterInMercatorCoordinateUnits() / meter;
    let previous = -1;
    let attacking = false;

    return {
        row, anchor, template, elevation, ground,
        view: new Matrix4(), viewWidth: 0, viewHeight: 0,
        animate(now: number, reduced: boolean) {
            const start = row.motion?.start;
            const threat = !reduced && start != null;
            // 同種の個体は待機時刻をそろえ、選択した個体だけ威嚇を先頭から再生する。
            const seconds = threat ? (now - start) / 1000 : reduced ? 0 : Math.floor(now / 125) / 8;
            if (attacking !== threat || previous !== seconds) {
                if (attacking !== threat || previous < 0) {
                    mixer.stopAllAction();
                    (threat ? attack : rest).reset().play();
                }
                mixer.setTime(seconds);
                previous = seconds;
                attacking = threat;
            }
            return threat;
        },
        release() {
            mixer.stopAllAction();
            mixer.uncacheRoot(model);
            anchor.removeFromParent();
            row.motion = undefined;
            row.button.classList.remove('world-boss-model');
        },
    };
}

/** 本体と精霊樹は同じ深度バッファに描く。DOMはHP、到着数、タップ操作だけを受け持つ。 */
export function createBossModels(map: WorldMap, markers: Map<number, BossMarker>, origin: MercatorCoordinate, loadModel: LoadModel) {
    const group = new Group();
    const templates = new Map<string, Template>();
    const instances = new Map<number, ReturnType<typeof place>>();
    const reduced = matchMedia('(prefers-reduced-motion: reduce)');
    const projected = new Vector3();
    const offset = new Vector3();
    const matrix = new Matrix4();
    let threatening = false;

    // マスの高さ・地図の回転・遠近を本体と同じ行列で反映する。横位置は装飾を除いた胴体の軸。
    function align(instance: ReturnType<typeof place>, projection: Matrix4, w: number, h: number) {
        const { anchor, template, row } = instance;
        anchor.updateMatrix();
        matrix.multiplyMatrices(projection, anchor.matrix);
        // 待機・威嚇のアニメーションだけなら、投影し直したりDOMを書き換えたりしない。
        if (instance.viewWidth === w && instance.viewHeight === h && instance.view.equals(matrix)) return;
        instance.view.copy(matrix);
        instance.viewWidth = w;
        instance.viewHeight = h;
        const center = projected.copy(template.center).applyMatrix4(matrix);
        const x = (1 + center.x) * w / 2;
        const y = (1 - center.y) * h / 2;
        const e = matrix.elements;
        const depth = e[7] * template.center.y + e[11] * template.center.z + e[15];
        const width = template.width * Math.hypot(e[0], e[8]) * w / (2 * depth);
        anchor.visible = width > 0 && x > -width && x < w + width && y > -width && y < h + width;
        if (!anchor.visible) return;
        const base = map.project(row.marker.getLngLat());
        let top = Infinity, bottom = -Infinity;
        for (const point of template.outline) {
            const screenY = (1 - projected.copy(point).applyMatrix4(matrix).y) * h / 2;
            top = Math.min(top, screenY);
            bottom = Math.max(bottom, screenY);
        }
        const hp = Math.min(11, Math.max(3, width * 0.08));
        top -= hp + Math.max(3, width * 0.06);
        const style = row.button.style;
        style.setProperty('--boss-width', width.toFixed(1) + 'px');
        style.setProperty('--boss-height', (bottom - top).toFixed(1) + 'px');
        style.setProperty('--boss-hp-height', hp.toFixed(1) + 'px');
        style.setProperty('--boss-position', (x - base.x).toFixed(1) + 'px ' + ((top + bottom) / 2 - base.y).toFixed(1) + 'px');
    }

    function update(now: number, heights: ReadonlyMap<string, number>, projection: Matrix4) {
        threatening = false;
        for (const [id, instance] of instances) {
            if (markers.get(id) === instance.row) continue;
            instance.release();
            instances.delete(id);
        }
        if (!markers.size || map.getZoom() < BG_GRID_MIN_ZOOM) return false;
        let visible = false;
        let bounds: ReturnType<WorldMap['getBounds']> | undefined;
        const { clientWidth, clientHeight } = map.getCanvas();
        for (const [id, row] of markers) {
            if (row.pin.preview) continue;
            const {code, hex} = row.pin;
            let instance = instances.get(id);
            if (!instance) {
                // 広域から拡大した直後、次の範囲取得を待つ間に画面外の個体まで生成しない。
                bounds ??= map.getBounds();
                if (!bounds.contains(row.marker.getLngLat())) continue;
                const template = templates.get(code);
                if (!template) {
                    // 共通ローダーで4種を各1回だけ取得。取得中に消えた開催を復活させない。
                    // コードは既存の開催と共通。旧モデルのブラウザキャッシュと区別する。
                    loadModel(bossAssetUrl(code, 'glb'), source => {
                        templates.set(code, prepareBossModel(source));
                        map.triggerRepaint();
                    });
                    continue;
                }
                instance = place(row, template, origin);
                instances.set(id, instance);
                group.add(instance.anchor);
            }
            // 単体なら胴体の軸、討伐隊が向かっている間は足元をマス中央にして手前に妖精を並べる。
            const { anchor, ground, template } = instance;
            anchor.position.copy(ground);
            if (!row.hasParty) {
                bossGroundOffset(template.center, template.width, projection, offset);
                anchor.position.addScaledVector(offset, anchor.scale.x);
            }
            anchor.position.y = (heights.get(hex) ?? 0) * instance.elevation;
            align(instance, projection, clientWidth, clientHeight);
            if (!instance.anchor.visible) continue;
            visible = true;
            if (instance.animate(now, reduced.matches)) threatening = true;
        }
        return visible;
    }
    return {
        group, update,
        threatening: () => threatening,
        animates: () => !reduced.matches && !document.hidden,
        dispose() {
            for (const instance of instances.values()) instance.release();
            instances.clear();
            templates.clear();
        },
    };
}
