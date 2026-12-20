// プロジェクト直下から node work/hivee-party/build.cjs で比較用の単一 HTML を作り直せる。
const { readFileSync, writeFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { Script } = require('node:vm');
const three = resolve(__dirname, '../../node_modules/three');
const models = resolve(__dirname, '../../public/assets/images/characters');
const read = (base, file) => readFileSync(resolve(base, file), 'utf8');
const clips = ['idle', 'walk', 'hand-up', 'pick-up'];
// アプリが読む3体だけを埋め込む。過去の試作やバックアップの取り違えを防ぐ。
const files = ['map-hunter-elf.glb', 'map-gatherer-elf.glb', 'map-villager-girl.glb'];

// Windows から WSL の依存を読めるよう、ネイティブのバンドラーを使わず、この版の
// Three.js に必要な名前付き import / export のみを閉じた関数へまとめる。
const dependencies = {
    './three.core.js': 'threeCore',
    'three': 'THREE',
    '../utils/BufferGeometryUtils.js': 'geometryUtils',
    '../utils/SkeletonUtils.js': 'skeletonUtils',
};
function dependency(name) {
    if (!Object.hasOwn(dependencies, name)) throw new Error('Unsupported dependency ' + name);
    return dependencies[name];
}
function entries(list) {
    return list.split(',').map(name => name.trim()).filter(Boolean).map(name => name.split(/\s+as\s+/));
}
function bundle(name, path) {
    const output = [];
    const source = read(three, path)
        .replace(/^import\s*\{([^}]*)\}\s*from\s*['"]([^'"]+)['"]\s*;/gm, (_, list, moduleName) =>
            'const { ' + entries(list).map(pair => pair.join(': ')).join(', ') + ' } = ' + dependency(moduleName) + ';')
        .replace(/^export\s*\{([^}]*)\}\s*(?:from\s*['"]([^'"]+)['"]\s*)?;/gm, (_, list, moduleName) => {
            const prefix = moduleName ? dependency(moduleName) + '.' : '';
            for (const [local, alias = local] of entries(list)) output.push(alias + ': ' + prefix + local);
            return '';
        });
    if (output.length === 0) throw new Error('Module structure changed in ' + path);
    return 'const ' + name + ' = (() => {\n' + source + '\nreturn {\n' + output.join(',\n') + '\n};\n})();\n';
}
const libraries = [
    '/*\n' + read(three, 'LICENSE') + '\n*/',
    bundle('threeCore', 'build/three.core.js'),
    bundle('THREE', 'build/three.module.js'),
    bundle('geometryUtils', 'examples/jsm/utils/BufferGeometryUtils.js'),
    bundle('skeletonUtils', 'examples/jsm/utils/SkeletonUtils.js'),
    bundle('loader', 'examples/jsm/loaders/GLTFLoader.js'),
].join('\n');

// ローカルで配る HTML の読み込み処理を使って検査する。画像のデコードはブラウザに任せる。
global.self = global;
global.createImageBitmap = async blob => {
    if (!blob.size) throw new Error('Empty texture');
    return { width: 1, height: 1, close() {} };
};
global.ProgressEvent ??= class ProgressEvent {};
const { THREE, loader } = new Script('(() => {"use strict";\n' + libraries + '\nreturn { THREE, loader };})();').runInThisContext();

async function inspect(file, bytes) {
    const { scene, animations } = await new loader.GLTFLoader().parseAsync(Uint8Array.from(bytes).buffer, '');
    const mixer = new THREE.AnimationMixer(scene);
    const bounds = new THREE.Box3().setFromObject(scene, true);
    const height = bounds.max.y - bounds.min.y;
    const center = bounds.getCenter(new THREE.Vector3());
    center.y = bounds.min.y;
    const head = scene.getObjectByName('Head');
    const isUser = file === files[2];
    if (!head || !Number.isFinite(height) || height <= 0) throw new Error('Invalid character ' + file);
    if (!isUser && clips.some(name => !animations.some(clip => clip.name === name))) {
        throw new Error(file + ' needs all four fairy motions');
    }

    // 立位の寸法だけではジャンプ・収穫時に装備が切れる。動作ごとの実頂点から
    // 全方位で収まる横幅と、ピッチに応じた上下の余白をあらかじめ求めておく。
    const anchor = center.toArray();
    const frames = {};
    const point = new THREE.Vector3();
    const motions = animations.length ? animations : [null];
    for (const clip of motions) {
        if (clip && (!clip.validate() || !(clip.duration > 0) || !clips.includes(clip.name))) {
            throw new Error('Invalid clip ' + clip.name);
        }
        if (clip) mixer.clipAction(clip).play();
        let radius = 0, bottom = Infinity, top = -Infinity;
        const bands = new Map();
        const samples = clip ? 40 : 0;
        for (let i = 0; i <= samples; i++) {
            if (clip) mixer.update(i === 0 ? 0 : clip.duration / samples);
            scene.updateMatrixWorld(true);
            scene.traverse(mesh => {
                if (!mesh.isMesh) return;
                const count = mesh.geometry.getAttribute('position').count;
                for (let j = 0; j < count; j++) {
                    mesh.getVertexPosition(j, point).applyMatrix4(mesh.matrixWorld).sub(center).divideScalar(height);
                    const r = Math.sqrt(point.x * point.x + point.z * point.z);
                    const band = Math.round(point.y * 32);
                    bands.set(band, Math.max(bands.get(band) || 0, r));
                    radius = Math.max(radius, r);
                    top = Math.max(top, point.y);
                    bottom = Math.min(bottom, point.y);
                }
            });
        }
        mixer.stopAllAction();
        if (!Number.isFinite(radius + top + bottom) || top <= bottom) throw new Error('Invalid pose ' + file);
        const fixed = x => Number(x.toFixed(5));
        frames[clip?.name || 'static'] = {
            width: fixed(2.1 * radius),
            center: fixed((top + bottom) / 2),
            height: fixed((top - bottom) * 1.12),
            bands: Array.from(bands, ([band, r]) => [band / 32, fixed(r)]),
        };
    }
    console.log(file, bytes.length, 'bytes', Object.keys(frames).join(' / '));
    return { anchor, height, frames };
}

async function build() {
    const bytes = files.map(file => readFileSync(resolve(models, file)));
    const layout = await Promise.all(bytes.map((data, i) => inspect(files[i], data)));
    const source = '(() => {\n"use strict";\n' + libraries + '\nconst layout = ' + JSON.stringify(layout) +
        ';\n' + read(__dirname, 'viewer.js') + '\n})();';
    new Script(source);
    if (/<\/script/i.test(source)) throw new Error('Unexpected closing tag in scripts');
    const html = read(__dirname, 'template.html')
        .replace('<!-- MODELS -->', () => bytes.map((data, i) =>
            '<script type="application/octet-stream" id="model' + i + '">' + data.toString('base64') + '</script>').join('\n'))
        .replace('/* VIEWER */', () => source);
    // ファイルを入れ替えた後もプレビュー内の GLB と本体が一致していることを検証する。
    const embedded = Array.from(html.matchAll(/<script type="application\/octet-stream" id="model\d">([^<]+)<\/script>/g),
        match => Buffer.from(match[1], 'base64'));
    if (embedded.length !== bytes.length || embedded.some((data, i) => !data.equals(bytes[i]))) throw new Error('Missing models');
    if (!process.argv.includes('--test')) {
        writeFileSync(resolve(__dirname, 'preview.html'), html);
        console.log('preview.html', Buffer.byteLength(html), 'bytes');
    }
}
build().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
