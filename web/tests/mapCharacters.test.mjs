import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';
import { latLngToCell, gridRing } from 'h3-js';
import { mapCharacters } from '../resources/js/pages/world/map/mapCharacters.ts';
import { bossActivityAt, bossStatus } from '../resources/js/pages/world/components/bosses/state.ts';
import { AnimationMixer, Box3, Texture } from 'three';
import { GLTFLoader } from 'three/addons/loaders/GLTFLoader.js';

const home = latLngToCell(34.70, 135.49, 8), target = gridRing(home, 1)[0];
const start = '2026-12-06T09:00:00Z', arrive = '2026-12-06T09:01:00Z';
const leave = '2026-12-06T09:02:00Z', back = '2026-12-06T09:03:00Z';
const fairy = { id: 7, name: 'こはる', specialty: 2, stay_village: { hex_id: home } };

test('移籍中は本人だけが歩き、経路と到着時刻をタップ表示に渡す', () => {
    const party = [fairy, {...fairy,id:8}];
    const journey = {path:[home,target], start:100, end:160, offsets:[1]};
    const models = mapCharacters(party, [], [], journey, '旅人');
    assert.equal(models.length, 1);
    assert.equal(models[0].name, '旅人');
    assert.deepEqual(models[0].activity, {phase:'transferring',until:160000});
    assert.deepEqual(models[0].trip, {path:journey.path, offsets:[1], start:100000,end:160000});
    // 到着後は通常の地図に戻る。
    assert.equal(mapCharacters(party, [], [], null).length, 2);
});
const trip = { members: [{ id: 7, mine: true }], origin: home, target,
    route: { out: { path: [home, target] }, back: { path: [target, home] } },
    departed_at: start, harvest_at: arrive, return_departure_at: leave, return_at: back };

// 派遣の時刻はサーバーで秒、歩行・カウントダウン側でミリ秒。
// 浅瀬の妖怪を使い、派遣中の名前も開催データから引き継ぐ。
const raid = {character_id:7,event_id:12,name:'栄螺鬼',target,sent_at:100,arrives_at:160,next_at:200,
    return_started_at:null,returns_at:null,route:{out:[home,target],back:[target,gridRing(home,1)[1],home]}};

test('駐屯・遠征・討伐で確定した通過時刻を地図の歩行に渡す', () => {
    // 復路だけ異なる時刻を渡し、往路の時間配分を流用していないことも確認する。
    const path = raid.route.back.toReversed();
    const offsets = [0.2, 1];
    const moving = {...fairy, destination_village: {hex_id:target}, travel_path:path, travel_offsets:offsets, departed_at:start, arrives_at:arrive};
    assert.deepEqual(mapCharacters([moving], [])[0].trip.offsets, offsets);
    const harvest = {...trip, state:'outbound', route:{...trip.route, out:{path, offsets}}};
    assert.deepEqual(mapCharacters([fairy], [harvest])[0].trip.offsets, offsets);
    const returning = bossActivityAt({...raid, return_started_at:200, returns_at:270,
        route:{...raid.route, out:path, out_offsets:offsets, back_offsets:[0.7, 1]}}, 220000);
    assert.deepEqual(mapCharacters([fairy], [], [returning])[0].trip.offsets, [0.7, 1]);
});

test('討伐も往路・現地待機・帰還で地図から消えず、右下と同じタイミングで切り替わる', () => {
    const out = bossActivityAt(raid,159999);
    const [walking] = mapCharacters([fairy],[],[out]);
    assert.deepEqual(walking.trip,{path:[home,target],start:100000,end:160000});
    assert.equal(bossStatus(out).label,'移動中');
    const waiting = bossActivityAt(raid,160000);
    const other = bossActivityAt({...raid,character_id:8},160000);
    const [first,second] = mapCharacters([fairy,{...fairy,id:8}],[],[waiting,other]);
    assert.equal(first.hexId,target);
    assert.equal(first.trip,null);
    assert.deepEqual(first.activity,{phase:'bossWaiting',until:200000});
    assert.equal(bossStatus(waiting).label,'現地待機');
    assert.equal(first.boss.count,2);
    assert.notEqual(first.boss.index,second.boss.index);
    const back = bossActivityAt({...raid,return_started_at:200,returns_at:270},220000);
    const [returning] = mapCharacters([fairy],[],[back]);
    assert.deepEqual(returning.trip,{path:raid.route.back,start:200000,end:270000});
    assert.equal(bossStatus(back).label,'帰還中');
    assert.equal(mapCharacters([fairy],[],[])[0].hexId,home);
});

test('到着前に討伐が終わると往路の途中から帰還し、同一マスへの派遣にも歩行区間がある', () => {
    // 地形・理解度のある経路は往路の進捗を逆向きの通過時間に換算済み。
    const path = raid.route.back.toReversed();
    const recalled = bossActivityAt({...raid, arrives_at:220, return_started_at:170, returns_at:240,
        route:{...raid.route, out:path, out_offsets:[1/6, 1], turn_offsets:[0.75, 1], turn_from:0.875}}, 180000);
    assert.deepEqual(mapCharacters([fairy], [], [recalled])[0].trip,
        {path, start:170000, end:240000, reverseFrom:0.875, offsets:[0.75, 1]});
    const early = bossActivityAt({...raid,return_started_at:115,returns_at:130},120000);
    const [turning] = mapCharacters([fairy],[],[early]);
    assert.deepEqual(turning.trip,{path:raid.route.out,start:115000,end:130000,reverseFrom:0.25});
    const nearby = bossActivityAt({...raid,target:home,route:{out:[home],back:[home]}},110000);
    assert.deepEqual(mapCharacters([fairy],[],[nearby])[0].trip.path,[home,home]);
});

async function loadMapCharacter(fileName) {
    // Nodeには画像デコーダがない。モデル・骨格・動作は実ファイルを読み、テクスチャだけ代用する。
    const loader = new GLTFLoader().register(() => ({
        name: 'headlessTextures', loadTexture: async () => new Texture(),
    }));
    const file = readFileSync(new URL('../public/assets/images/characters/' + fileName, import.meta.url));
    return loader.parseAsync(file.buffer.slice(file.byteOffset, file.byteOffset + file.byteLength), '');
}

test('所属村の村人は待機中に呼吸とまばたきを繰り返す', async () => {
    // 待機だけの村人でも、実際にミキサーを進めて胸とまぶたが動くことを確認する。
    const {scene, animations} = await loadMapCharacter('map-villager-girl.glb');
    assert.deepEqual(animations.map(clip => clip.name), ['idle']);
    const [idle] = animations;
    assert.ok(idle.validate());
    const chest = scene.getObjectByName('Chest');
    const face = scene.getObjectByName('Face');
    const blink = face.morphTargetDictionary.Blink;
    const mixer = new AnimationMixer(scene);
    mixer.clipAction(idle).play();
    mixer.setTime(0);
    const initial = chest.quaternion.clone();
    let maxAngle = 0, closed = 0;
    // 短いまばたきも見落とさないよう、実際のキーフレーム時刻でサンプリングする。
    const times = new Set(idle.tracks.flatMap(track => [...track.times]));
    for (const time of times) {
        mixer.setTime(time);
        maxAngle = Math.max(maxAngle, chest.quaternion.angleTo(initial));
        closed = Math.max(closed, face.morphTargetInfluences[blink]);
    }
    assert.ok(maxAngle > 0.001);
    assert.ok(closed > 0.9);
    mixer.setTime(idle.duration);
    assert.equal(face.morphTargetInfluences[blink], 0);
});

test('GLBの出発待ちは両足で跳んで着地し、収穫は直立からしゃがんで立ち上がる', async () => {
    for (const [species, hand, grip] of [['hunter','LArm','BowGrip'],['gatherer','RArm','StaffGrip']]) {
        const {scene, animations} = await loadMapCharacter('map-' + species + '-elf.glb');
        // 地図は頭の位置を投影して妖精のタップ範囲を決める。
        assert.ok(scene.getObjectByName('Head'));
        assert.deepEqual(animations.map(a => a.name), ['idle', 'walk', 'pick-up', 'hand-up']);
        assert.equal(scene.getObjectByName(grip).parent.name, hand);
        const mixer = new AnimationMixer(scene);
        for (const clip of animations) {
            assert.ok(clip.validate());
            for (const track of clip.tracks) assert.ok(scene.getObjectByName(track.name.split('.')[0]), track.name);
            const action = mixer.clipAction(clip).play();
            const sample = (fraction) => {
                mixer.setTime(clip.duration * fraction);
                scene.updateMatrixWorld(true);
                const feet = ['RShin','LShin'].map(n => new Box3().setFromObject(scene.getObjectByName(n), true).min.y);
                return { feet, hip: scene.getObjectByName('Hips').position.y, knee: scene.getObjectByName('RShin').rotation.x,
                    arm: Math.abs(scene.getObjectByName(hand).rotation.z) };
            };
            if (clip.name === 'pick-up') {
                const standing = sample(0), crouching = sample(0.5), standingAgain = sample(0.96);
                assert.ok(standing.hip - crouching.hip > 0.3 && crouching.knee > 2);
                assert.ok(crouching.feet.every(y => Math.abs(y) < 0.06));
                assert.ok(Math.abs(standing.hip - standingAgain.hip) < 0.01 && Math.abs(standingAgain.knee) < 0.05);
            }
            if (clip.name === 'hand-up') {
                const start = sample(0), airborne = sample(0.44), landed = sample(0.68), settled = sample(0.98);
                assert.ok(airborne.feet.every((y, i) => y - start.feet[i] > 0.45) && airborne.arm > 2);
                assert.ok(landed.feet.every(y => Math.abs(y) < 0.05) && landed.knee > 1);
                assert.ok(Math.abs(start.hip - settled.hip) < 0.01);
            }
            action.stop();
        }
    }
});

test('待機・往路・収穫・復路が同じ妖精の状態と期限を引き継ぐ', () => {
    for (const [state, next_at, hex, path] of [
        ['waiting', start, home, null], ['outbound', arrive, home, [home, target]],
        ['harvesting', leave, target, null], ['returning', back, target, [target, home]],
    ]) {
        const [model] = mapCharacters([fairy], [{...trip, state, next_at}]);
        assert.equal(model.name, 'こはる');
        assert.equal(model.hexId, hex);
        assert.deepEqual(model.activity, {phase: state, until: Date.parse(next_at)});
        assert.deepEqual(model.trip?.path ?? null, path);
        if (state === 'returning') assert.equal(model.trip.start, Date.parse(leave));
    }
});

test('他人の募集や完了済み遠征は表示せず、通常の駐屯移動は到着まで表示する', () => {
    const trips = [{...trip, state:'waiting', members:[{id:7,mine:false}], next_at:start}, {...trip,state:'done'}];
    assert.equal(mapCharacters([fairy], trips)[0].activity, null);
    const moving = {...fairy, destination_village:{hex_id:target}, travel_path:[home,target], departed_at:start, arrives_at:arrive};
    assert.deepEqual(mapCharacters([moving], trips)[0].activity, {phase:'relocating', until:Date.parse(arrive)});
});

test('駐屯地内の収穫でも現地の残り時間を持つ', () => {
    const [model] = mapCharacters([fairy], [{ ...trip, state:'harvesting', target:home, next_at:leave, route:null }]);
    assert.equal(model.hexId, home);
    assert.equal(model.trip, null);
    assert.equal(model.activity.until, Date.parse(leave));
});

test('別駐屯地の妖精は自分の経路で先発し、早着すると狩場で主催を待つ', () => {
    const camp = gridRing(home, 1)[1];
    const guest = {...fairy, stay_village:{hex_id:camp}};
    const member = {id:7, mine:true, departed_at:start, arrives_at:arrive,
        route:{out:{path:[camp,target]},back:{path:[target,camp]}}};
    const booking = {...trip, state:'waiting', harvest_at:leave, members:[member]};
    const run = m => mapCharacters([guest], [{...booking, members:[m]}])[0];
    assert.deepEqual(run(member).trip.path, [camp,target]);
    assert.equal(run(member).activity.until, Date.parse(arrive));
    const early = run({...member, awaiting_host:true});
    assert.equal(early.hexId, target);
    assert.deepEqual(early.activity, {phase:'rendezvous', until:Date.parse(leave)});
    assert.equal(early.trip, null);
    assert.equal(run({...member, settled_at:back}).activity, null);
});
