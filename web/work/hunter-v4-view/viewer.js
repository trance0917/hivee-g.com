// 同じカメラと再生位置を使い、手や顔の差を左右で見比べられるようにする。
const el = id => document.getElementById(id);
const canvas = el('canvas');
const progress = el('progress');
const radians = THREE.MathUtils.degToRad;
const clamp = THREE.MathUtils.clamp;
const presets = {
    front: [0, 0],
    diagonal: [36, 7],
    map: [0, 35],
    back: [180, 0],
};
// 待機時の全高を 1 とし、出発時に頭上へ上げる装備と収穫時に横へ伸びる手元に余白を取る。
const framing = {
    'idle':    { width: .81, height: 1.14, center: .5 },
    'walk':    { width: .81, height: 1.15, center: .5 },
    'hand-up': { width: .99, height: 1.32, center: .58 },
    'pick-up': { width: 1.17, height: 1.19, center: .5 },
};

function contactShadow() {
    const bitmap = document.createElement('canvas');
    bitmap.width = bitmap.height = 128;
    const context = bitmap.getContext('2d');
    const tint = context.createRadialGradient(64, 64, 0, 64, 64, 64);
    tint.addColorStop(0, 'rgba(91,60,25,.28)');
    tint.addColorStop(.56, 'rgba(91,60,25,.13)');
    tint.addColorStop(1, 'rgba(91,60,25,0)');
    context.fillStyle = tint;
    context.fillRect(0, 0, 128, 128);
    const shadow = new THREE.Mesh(new THREE.PlaneGeometry(.63, .4),
        new THREE.MeshBasicMaterial({ map: new THREE.CanvasTexture(bitmap), transparent: true, depthWrite: false }));
    shadow.rotation.x = -Math.PI / 2;
    return shadow;
}
async function load(id) {
    // file:// のまま開けるよう、画像も含めてモデル全体を HTML に埋め込む。
    const data = Uint8Array.from(atob(el(id).textContent.trim()), ch => ch.charCodeAt(0));
    const { scene: model, animations } = await new loader.GLTFLoader().parseAsync(data.buffer, '');
    const scene = new THREE.Scene();
    const mixer = new THREE.AnimationMixer(model);
    const actions = new Map(animations.map(clip => [clip.name, mixer.clipAction(clip)]));
    const body = new THREE.Group();
    const box = new THREE.Box3().setFromObject(model, true);
    const center = box.getCenter(new THREE.Vector3());
    const scale = 1 / box.getSize(new THREE.Vector3()).y;
    body.add(model);
    body.scale.setScalar(scale);
    body.position.set(-center.x * scale, -box.min.y * scale, -center.z * scale);
    // 地図の暖色の光源に合わせる。左右で陰影の変化がずれないよう固定する。
    const sky = new THREE.HemisphereLight(0xfff8ec, 0xa69e92, 2);
    const sun = new THREE.DirectionalLight(0xfff0dc, 2);
    sun.position.set(-1, 3, 2);
    const fill = new THREE.DirectionalLight(0xfff9f2, 1.3);
    fill.position.set(0, .8, 1);
    scene.add(body, sky, sun, fill, contactShadow());
    return { scene, mixer, actions };
}
function pressed(group, key) {
    for (const button of el(group).querySelectorAll('button')) {
        button.setAttribute('aria-pressed', String(button.dataset.key === key));
    }
}
async function start() {
    const renderer = new THREE.WebGLRenderer({ canvas, antialias: true, alpha: true });
    const views = await Promise.all([load('original'), load('trial')]);
    const camera = new THREE.OrthographicCamera(-.5, .5, .5, -.5, .01, 12);
    const target = new THREE.Vector3();
    let yaw = 0, pitch = 0, zoom = 1;
    let frame = framing.idle;
    let phase = 0, duration = 1, playing = true, dirty = true;
    let half = 1, height = 1;
    function resize() {
        // スマホでも左右が同じピクセル幅になるよう描画解像度を偶数に丸める。
        const ratio = Math.min(2, window.devicePixelRatio || 1);
        half = Math.max(1, Math.round(canvas.clientWidth * ratio / 2));
        height = Math.max(1, Math.round(canvas.clientHeight * ratio));
        renderer.setSize(half * 2, height, false);
        dirty = true;
    }
    function draw() {
        // 縦長の画面では装備が左右で切れない横幅を優先。拡大時には顔に少し寄せる。
        const span = Math.max(frame.height, frame.width * height / half) / zoom;
        camera.top = span / 2;
        camera.bottom = -camera.top;
        camera.right = camera.top * half / height;
        camera.left = -camera.right;
        camera.updateProjectionMatrix();
        target.set(0, frame.center + (.77 - frame.center) * clamp(zoom - 1, 0, 1), 0);
        camera.position.setFromSphericalCoords(4, Math.PI / 2 - radians(pitch), radians(yaw)).add(target);
        camera.lookAt(target);
        renderer.setScissorTest(true);
        views.forEach(({ scene, mixer, active }, index) => {
            active.time = phase * active.getClip().duration;
            mixer.update(0);
            renderer.setScissor(half * index, 0, half, height);
            renderer.setViewport(half * index, 0, half, height);
            renderer.render(scene, camera);
        });
        progress.value = Math.round(phase * 1000);
        progress.style.setProperty('--pct', phase * 100 + '%');
        el('time').textContent = (phase * duration).toFixed(2) + ' / ' + duration.toFixed(2) + ' s';
        dirty = false;
    }
    function selectMotion(key) {
        frame = framing[key];
        for (const view of views) {
            view.mixer.stopAllAction();
            view.active = view.actions.get(key).reset().play();
            // 再生位置は共通タイマーで決める。停止中もつまみを動かせるようにする。
            view.active.paused = true;
        }
        duration = views[0].active.getClip().duration;
        phase = 0;
        pressed('motions', key);
        dirty = true;
    }
    function selectAngle(key) {
        [yaw, pitch] = presets[key];
        pressed('angles', key);
        dirty = true;
    }
    function setZoom(value) {
        zoom = clamp(value, .65, 3);
        el('reset').textContent = Math.round(zoom * 100) + '%';
        el('minus').disabled = zoom <= .65;
        el('plus').disabled = zoom >= 3;
        dirty = true;
    }
    function setPlaying(value) {
        playing = value;
        el('play').setAttribute('aria-pressed', String(value));
        el('play').setAttribute('aria-label', value ? '一時停止' : '再生');
    }
    for (const button of el('motions').querySelectorAll('button')) button.onclick = () => selectMotion(button.dataset.key);
    for (const button of el('angles').querySelectorAll('button')) button.onclick = () => selectAngle(button.dataset.key);
    el('play').onclick = () => setPlaying(!playing);
    el('minus').onclick = () => setZoom(zoom / 1.2);
    el('plus').onclick = () => setZoom(zoom * 1.2);
    el('reset').onclick = () => { setZoom(1); selectAngle('front'); };
    progress.oninput = () => {
        setPlaying(false);
        phase = Number(progress.value) / 1000;
        dirty = true;
    };
    canvas.addEventListener('wheel', event => {
        event.preventDefault();
        setZoom(zoom * Math.exp(-clamp(event.deltaY, -120, 120) * .002));
    }, { passive: false });
    // ポインターを追跡し、指が一本なら回転、二本なら拡大縮小する。
    const pointers = new Map();
    canvas.onpointerdown = event => {
        if (event.button !== 0) return;
        canvas.setPointerCapture(event.pointerId);
        pointers.set(event.pointerId, event);
    };
    canvas.onpointermove = event => {
        const last = pointers.get(event.pointerId);
        if (!last) return;
        pointers.set(event.pointerId, event);
        if (pointers.size === 1) {
            yaw -= (event.clientX - last.clientX) * .53;
            pitch = clamp(pitch + (event.clientY - last.clientY) * .38, -21, 78);
            pressed('angles', null);
            dirty = true;
        } else if (pointers.size === 2) {
            const other = [...pointers.values()].find(point => point.pointerId !== event.pointerId);
            const distance = point => Math.max(5, Math.hypot(point.clientX - other.clientX, point.clientY - other.clientY));
            setZoom(zoom * distance(event) / distance(last));
        }
    };
    canvas.onlostpointercapture = event => pointers.delete(event.pointerId);
    new ResizeObserver(resize).observe(canvas);
    resize();
    selectAngle('front');
    selectMotion('idle');
    setPlaying(!matchMedia('(prefers-reduced-motion: reduce)').matches);
    draw();
    el('status').hidden = true;
    let previous = performance.now();
    function animate(now) {
        if (playing) {
            phase = (phase + Math.max(0, Math.min(now - previous, 100)) / (1000 * duration)) % 1;
            dirty = true;
        }
        previous = now;
        if (dirty) draw();
        requestAnimationFrame(animate);
    }
    requestAnimationFrame(animate);
}
start().catch(error => {
    console.error(error);
    el('status').textContent = '3D表示を開始できませんでした。WebGL 2 が有効なブラウザで開いてください。';
});
