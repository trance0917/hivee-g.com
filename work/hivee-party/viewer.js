// 同じカメラと再生位置を使い、手や顔の差を同時に見比べられるようにする。
const el = id => document.getElementById(id);
const canvas = el('canvas');
const progress = el('progress');
const radians = THREE.MathUtils.degToRad;
const clamp = THREE.MathUtils.clamp;
const presets = {
    front: [0, 0],
    diagonal: [-34, 8],
    face: [-10, 3],
    map: [0, 35],
    back: [180, 0],
};
const names = { idle: '待機', walk: '歩行', 'hand-up': '出発', 'pick-up': '収穫', static: '静止' };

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
async function load(info, index) {
    const id = 'model' + index;
    // file:// のまま開けるよう、画像も含めてモデル全体を HTML に埋め込む。
    const data = Uint8Array.from(atob(el(id).textContent.trim()), ch => ch.charCodeAt(0));
    const { scene: model, animations } = await new loader.GLTFLoader().parseAsync(data.buffer, '');
    const scene = new THREE.Scene();
    const mixer = new THREE.AnimationMixer(model);
    const actions = new Map(animations.map(clip => [clip.name, mixer.clipAction(clip)]));
    const body = new THREE.Group();
    // 待機時の全高を1として足元をそろえ、衣装のディテールを比較する。
    body.add(model);
    body.scale.setScalar(1 / info.height);
    body.position.fromArray(info.anchor).multiplyScalar(-1 / info.height);
    // 地図の暖色の光源に合わせる。モデル間で陰影の変化がずれないよう固定する。
    const sky = new THREE.HemisphereLight(0xfff8ec, 0xa69e92, 2);
    const sun = new THREE.DirectionalLight(0xfff0dc, 2);
    sun.position.set(-1, 3, 2);
    const fill = new THREE.DirectionalLight(0xfff9f2, 1.3);
    fill.position.set(0, .8, 1);
    scene.add(body, sky, sun, fill, contactShadow());
    return {
        index, scene, mixer, actions, frames: info.frames,
        label: el('label' + index), head: model.getObjectByName('Head'),
    };
}
function pressed(group, key) {
    for (const button of el(group).querySelectorAll('button')) {
        button.setAttribute('aria-pressed', String(button.dataset.key === key));
    }
}
async function start() {
    const renderer = new THREE.WebGLRenderer({ canvas, antialias: true, alpha: true });
    const views = await Promise.all(layout.map(load));
    const camera = new THREE.OrthographicCamera(-.5, .5, .5, -.5, .01, 12);
    const target = new THREE.Vector3(), head = new THREE.Vector3();
    let visible = views, motion = 'idle';
    let yaw = 0, pitch = 0, zoom = 1;
    let phase = 0, elapsed = 0, duration = 1, playing = true, dirty = true;
    let width = 1, height = 1;
    function resize() {
        // 3列を等しく描くため、描画バッファの幅を列数の倍数にそろえる。
        const ratio = Math.min(2, window.devicePixelRatio || 1);
        width = Math.max(1, Math.round(canvas.clientWidth * ratio / visible.length));
        height = Math.max(1, Math.round(canvas.clientHeight * ratio));
        renderer.setSize(width * visible.length, height, false);
        dirty = true;
    }
    function draw() {
        const elevation = radians(pitch);
        const lean = Math.abs(Math.sin(elevation));
        const rise = Math.cos(elevation);
        let low = Infinity, high = -Infinity, span = 0;
        // 横に伸びる杖や跳躍を含め、全員が同じ縮尺で収まる画角にする。
        for (const { frame } of visible) {
            low = Math.min(low, frame.center - frame.height / 2);
            high = Math.max(high, frame.center + frame.height / 2);
            span = Math.max(span, frame.width * height / width);
        }
        const center = (low + high) / 2;
        for (const { frame } of visible) {
            for (const [y, radius] of frame.bands) {
                const extent = Math.abs(y - center) * rise + radius * lean;
                span = Math.max(span, 2 * extent + .1);
            }
        }
        span = Math.max(span, high - low) / zoom;
        camera.top = span / 2;
        camera.bottom = -camera.top;
        camera.right = camera.top * width / height;
        camera.left = -camera.right;
        camera.updateProjectionMatrix();
        renderer.setScissorTest(true);
        visible.forEach(({ scene, mixer, active, head: anchor, selected }, index) => {
            if (active) {
                // 非対応の動作を選んだ場合の待機は、元の再生速度を維持する。
                active.time = selected === motion ? phase * active.getClip().duration :
                    elapsed % active.getClip().duration;
                mixer.update(0);
            }
            // 拡大では顔へ寄せ、収穫でかがんだ時も頭を追う。
            anchor.getWorldPosition(head);
            target.set(0, center, 0).lerp(head, clamp((zoom - 1) / .85, 0, 1));
            camera.position.setFromSphericalCoords(4, Math.PI / 2 - elevation, radians(yaw)).add(target);
            camera.lookAt(target);
            renderer.setScissor(width * index, 0, width, height);
            renderer.setViewport(width * index, 0, width, height);
            renderer.render(scene, camera);
        });
        progress.value = Math.round(phase * 1000);
        progress.style.setProperty('--pct', phase * 100 + '%');
        el('time').textContent = duration ? (phase * duration).toFixed(2) + ' / ' + duration.toFixed(2) + ' s' : '静止';
        dirty = false;
    }
    function selectMotion(key, preservePhase = false) {
        motion = key;
        duration = 0;
        for (const view of views) {
            view.mixer.stopAllAction();
            view.selected = view.actions.has(key) ? key : view.actions.has('idle') ? 'idle' : 'static';
            view.frame = view.frames[view.selected];
            view.active = view.actions.get(view.selected);
            view.label.querySelector('small').textContent = names[view.selected];
            if (view.active) {
                view.active.reset().play();
                // 停止中にもシークできるよう、時刻は描画の直前に揃える。
                view.active.paused = true;
                if (visible.includes(view) && view.selected === key) duration = view.active.getClip().duration;
            }
        }
        if (!preservePhase) phase = elapsed = 0;
        el('play').disabled = progress.disabled = !duration;
        pressed('motions', key);
        setPlaying(playing);
        dirty = true;
    }
    function selectCast(key) {
        visible = key === 'all' ? views : [views[Number(key)]];
        for (const view of views) view.label.hidden = !visible.includes(view);
        el('stage').toggleAttribute('data-single', visible.length === 1);
        for (const button of el('motions').querySelectorAll('button')) {
            button.disabled = !visible.some(view => view.actions.has(button.dataset.key));
        }
        const next = visible.some(view => view.actions.has(motion)) ? motion :
            visible.some(view => view.actions.has('idle')) ? 'idle' : 'static';
        selectMotion(next, next === motion);
        pressed('members', key);
        resize();
    }
    function selectAngle(key) {
        [yaw, pitch] = presets[key];
        setZoom(key === 'face' ? 1.9 : 1);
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
        el('play').setAttribute('aria-pressed', String(value && duration > 0));
        el('play').setAttribute('aria-label', value && duration ? '一時停止' : '再生');
    }
    for (const button of el('members').querySelectorAll('button')) button.onclick = () => selectCast(button.dataset.key);
    for (const button of el('motions').querySelectorAll('button')) button.onclick = () => selectMotion(button.dataset.key);
    for (const button of el('angles').querySelectorAll('button')) button.onclick = () => selectAngle(button.dataset.key);
    el('play').onclick = () => setPlaying(!playing);
    el('minus').onclick = () => setZoom(zoom / 1.2);
    el('plus').onclick = () => setZoom(zoom * 1.2);
    el('reset').onclick = () => selectAngle('front');
    progress.oninput = () => {
        setPlaying(false);
        phase = Number(progress.value) / 1000;
        elapsed = phase * duration;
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
    selectCast('all');
    selectAngle('front');
    setPlaying(!matchMedia('(prefers-reduced-motion: reduce)').matches);
    draw();
    el('status').hidden = true;
    let previous = performance.now();
    function animate(now) {
        if (playing && duration) {
            // 妖精が歩行を繰り返しても、ユーザーの長い待機ループを途中で巻き戻さない。
            const delta = Math.max(0, Math.min(now - previous, 100)) / 1000;
            elapsed += delta;
            phase = (phase + delta / duration) % 1;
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
