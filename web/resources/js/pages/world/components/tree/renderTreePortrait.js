import {AnimationMixer, Box3, DirectionalLight, HemisphereLight, OrthographicCamera, Scene, Vector3, WebGLRenderer} from 'three';
import {GLTFLoader} from 'three/addons/loaders/GLTFLoader.js';

// 専用に読み込んだGLBのテクスチャは複数の材質や属性から参照される。解放は各画像につき一度だけ。
function disposeTree(tree) {
    const textures = new Set();
    tree.traverse(mesh => {
        if (!mesh.isMesh) return;
        mesh.geometry.dispose();
        for (const material of [mesh.material].flat()) {
            for (const value of Object.values(material)) if (value?.isTexture) textures.add(value);
            material.dispose();
        }
    });
    for (const texture of textures) {
        texture.dispose();
        texture.image?.close?.();
    }
}

export async function renderTreePortrait(canvas, url, signal, onReady, onError) {
    // マップ側のWebGL・材質・アニメーション状態とは共有せず、開いている間だけ保持する。
    const response = await fetch(url, {signal});
    if (!response.ok) throw new Error('精霊樹モデルを読み込めませんでした。');
    const {scene:tree, animations} = await new GLTFLoader().parseAsync(await response.arrayBuffer(), '');
    if (signal.aborted) return disposeTree(tree);

    let renderer, boundsObserver, visibilityObserver, frame;
    const mixer = new AnimationMixer(tree);
    signal.addEventListener('abort', () => {
        cancelAnimationFrame(frame);
        boundsObserver?.disconnect();
        visibilityObserver?.disconnect();
        mixer.stopAllAction();
        mixer.uncacheRoot(tree);
        disposeTree(tree);
        renderer?.dispose();
        renderer?.forceContextLoss();
    }, {once:true});

    renderer = new WebGLRenderer({canvas, alpha:true, antialias:true, powerPreference:'low-power'});
    const scene = new Scene();
    const key = new DirectionalLight(0xfff0dc, 2);
    key.position.set(-1, 3, 2);
    const fill = new DirectionalLight(0xfff9f2, 1.3);
    fill.position.set(0, 0.8, 1);
    scene.add(tree, new HemisphereLight(0xfff8ec, 0xa69e92, 2), key, fill);

    // わずかに見下ろして根元まで収める。変形用の余白を含むGLBの概算寸法ではなく実頂点で合わせる。
    tree.rotation.x = 0.16;
    const box = new Box3().setFromObject(tree, true);
    const size = box.getSize(new Vector3());
    const center = box.getCenter(new Vector3());
    const camera = new OrthographicCamera(-1, 1, 1, -1, 0.01, size.z + 2);
    camera.position.set(center.x, center.y, box.max.z + 1);
    const sway = animations.find(clip => clip.name === 'leaf_sway');
    if (sway) mixer.clipAction(sway).play();
    // GLBの専用メッシュだけを発光させ、葉や樹皮の色は維持する。
    const vein = tree.getObjectByName('Honey-gold_cambium');
    const crystal = tree.getObjectByName('Sapphire_crystals');

    // 非表示時は描画を止め、動きを抑える設定では静止画として一度だけ描画する。
    const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
    let visible = false, last = 0, ready = false;
    function draw(now) {
        if (signal.aborted || !visible || document.hidden) return;
        try {
            if (now - last >= 1000 / 24 || !last) {
                const seconds = motion.matches ? 0 : now / 1000;
                if (sway) mixer.setTime(seconds);
                if (vein) vein.material.emissiveIntensity = 1 + 5 * Math.sin(seconds * Math.PI) ** 4;
                if (crystal) crystal.material.emissiveIntensity = 1 + 0.65 * Math.sin(seconds * 1.3) ** 2;
                renderer.render(scene, camera);
                last = now;
                if (!ready) { ready = true; onReady(); }
            }
            if (!motion.matches && (sway || vein || crystal)) frame = requestAnimationFrame(draw);
        } catch { onError(); }
    }
    function refresh() {
        cancelAnimationFrame(frame);
        last = 0;
        if (!signal.aborted && visible && !document.hidden) frame = requestAnimationFrame(draw);
    }
    boundsObserver = new ResizeObserver(() => {
        const {clientWidth:w, clientHeight:h} = canvas;
        if (signal.aborted || !w || !h) return;
        renderer.setPixelRatio(Math.min(devicePixelRatio, 2, 1000 / w, 600 / h));
        renderer.setSize(w, h, false);
        camera.left = -w / h;
        camera.right = w / h;
        camera.zoom = 1.86 / Math.max(size.y, size.x * h / w);
        camera.updateProjectionMatrix();
        refresh();
    });
    boundsObserver.observe(canvas);
    visibilityObserver = new IntersectionObserver(([entry]) => {
        visible = entry.isIntersecting;
        refresh();
    });
    visibilityObserver.observe(canvas);
    document.addEventListener('visibilitychange', refresh, {signal});
    motion.addEventListener('change', refresh, {signal});
}
