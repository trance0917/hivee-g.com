// プロジェクト直下から node work/hunter-v4-view/build.cjs で比較用の単一 HTML を作り直せる。
const { readFileSync, writeFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { Script } = require('node:vm');
const three = resolve(__dirname, '../../node_modules/three');
// Compare the archived original and trial even after replacing the live map assets.
const models = resolve(__dirname, '../hivee-model-backups/before-party');
const read = (base, file) => readFileSync(resolve(base, file), 'utf8');
const clips = ['idle', 'walk', 'hand-up', 'pick-up'];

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

// WebGL を用いない検査でも、配布物のローダーでデータとアニメーションを実際に読む。
// Node にない画像デコーダだけを代替するので、色・見た目はブラウザで別途確認する。
async function verify(files) {
    global.self = global;
    global.createImageBitmap = async blob => {
        if (!blob.size) throw new Error('Empty texture');
        return { width: 1, height: 1, close() {} };
    };
    global.ProgressEvent ??= class ProgressEvent {};
    const { THREE, loader } = new Script('(() => {"use strict";\n' + libraries + '\nreturn { THREE, loader };})();').runInThisContext();
    for (const file of files) {
        const { scene, animations } = await new loader.GLTFLoader().parseAsync(Uint8Array.from(file).buffer, '');
        const mixer = new THREE.AnimationMixer(scene);
        const size = new THREE.Box3().setFromObject(scene, true).getSize(new THREE.Vector3());
        for (const name of clips) {
            const clip = THREE.AnimationClip.findByName(animations, name);
            if (!clip || !clip.validate() || !(clip.duration > 0)) throw new Error('Invalid clip ' + name);
            mixer.clipAction(clip).play();
            for (let i = 0; i < 10; i++) {
                mixer.update(clip.duration / 10);
                const bounds = new THREE.Box3().setFromObject(scene, true);
                if (bounds.isEmpty() || !bounds.max.toArray().every(Number.isFinite)) throw new Error('Invalid pose ' + name);
            }
            mixer.stopAllAction();
        }
        console.log(file.length, 'bytes', size.toArray().map(value => value.toFixed(3)).join(' x '), clips.join(' / '));
    }
}
async function build() {
    // V4 が未作成の段階でも検査できる。代用のまま利用者向けの HTML は出力しない。
    const test = process.argv.includes('--test');
    const original = readFileSync(resolve(models, 'map-hunter-elf.glb'));
    const trial = test ? original : readFileSync(resolve(models, 'map-hunter-elf-v4.glb'));
    if (!test && original.equals(trial)) throw new Error('V4 is identical to the original');
    const source = '(() => {\n"use strict";\n' + libraries + '\n' + read(__dirname, 'viewer.js') + '\n})();';
    new Script(source);
    if (/<\/script/i.test(source)) throw new Error('Unexpected closing tag in scripts');
    const html = read(__dirname, 'template.html')
        .replace('<!-- ORIGINAL -->', () => original.toString('base64'))
        .replace('<!-- TRIAL -->', () => trial.toString('base64'))
        .replace('/* VIEWER */', () => source);
    const embedded = Array.from(html.matchAll(/<script type="application\/octet-stream" id="[^"]+">([^<]+)<\/script>/g),
        match => Buffer.from(match[1], 'base64'));
    if (embedded.length !== 2 || !embedded[0].equals(original) || !embedded[1].equals(trial)) throw new Error('Missing models');
    await verify(embedded);
    if (!test) {
        writeFileSync(resolve(__dirname, 'compare.html'), html);
        console.log('compare.html', Buffer.byteLength(html), 'bytes');
    }
}
build().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
