// public/assets/sound/effect/ のファイル名（拡張子を除く）。登録した短い音を効果音ONのときだけ先読みする。
const effectNames = ['click-1', 'click-2'] as const;
type EffectName = (typeof effectNames)[number];

let context: AudioContext | null = null;
const buffers = new Map<EffectName, Promise<AudioBuffer | null>>();
const playing = new Set<EffectName>();

function loadEffect(audio: AudioContext, name: EffectName) {
    const cached = buffers.get(name);
    if (cached) return cached;

    const buffer = fetch(`/assets/sound/effect/${name}.mp3`)
        .then(async (response) => {
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            return audio.decodeAudioData(await response.arrayBuffer());
        })
        .catch((error) => {
            if (context === audio) {
                buffers.delete(name); // 一時的な取得失敗なら、次のクリックで再取得する。
                console.warn(`効果音「${name}」を読み込めませんでした。`, error);
            }
            return null;
        });
    buffers.set(name, buffer);
    return buffer;
}

/** DOMの属性指定と、地図のようにDOM要素を持たない操作で同じ音源を使う。 */
export async function playSoundEffect(name: EffectName) {
    const audio = context;
    if (!audio || playing.has(name)) return;

    // 読み込み中も含め、同じ音が鳴り終わるまでは連打を捨てる。後からまとめて鳴らさない。
    playing.add(name);
    try {
        const [buffer] = await Promise.all([
            loadEffect(audio, name),
            audio.state === 'running' ? undefined : audio.resume(),
        ]);
        if (context !== audio) return;
        if (buffer) {
            const source = audio.createBufferSource();
            source.buffer = buffer;
            source.connect(audio.destination);
            source.onended = () => {
                source.disconnect();
                if (context === audio) playing.delete(name);
            };
            source.start();
            return;
        }
    } catch (error) {
        if (context === audio) console.warn(`効果音「${name}」を再生できませんでした。`, error);
    }
    if (context === audio) playing.delete(name);
}

/** 効果音を有効にした期間に一度だけ登録する。画像などボタンの子要素を押しても親の指定が効く。 */
export function installSoundEffects() {
    if (typeof AudioContext === 'undefined') return;
    // 端末側でWeb Audioを利用できない場合も、ゲームは無音で続行できる。
    let audio: AudioContext;
    try {
        audio = new AudioContext();
    } catch {
        return;
    }
    context = audio;
    for (const name of effectNames) void loadEffect(audio, name);

    function onClick(event: MouseEvent) {
        if (!(event.target instanceof Element)) return;
        const target = event.target.closest('[sound-effect]');
        if (!target || target.closest(':disabled, [aria-disabled="true"]')) return;
        const effect = target.getAttribute('sound-effect');
        const name = effectNames.find((name) => name === effect);
        if (name) void playSoundEffect(name);
    }
    document.addEventListener('click', onClick, true);
    return () => {
        document.removeEventListener('click', onClick, true);
        context = null;
        buffers.clear();
        playing.clear();
        void audio.close();
    };
}
