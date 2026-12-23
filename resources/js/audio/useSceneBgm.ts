import { useEffect, useRef } from 'react';
import { useBgmPreference } from './bgmPreference';

// 登録するのは曲名だけ。音源の取得はシーンがその曲を指定したときに始まる。
type BgmTrack = 'bgm-1' | 'bgm-2' | 'bgm-3' | 'bgm-4' | 'bgm-5';

/** シーン側で曲名を指定する。曲名の変更で切り替え、null または画面離脱で停止する。 */
export function useSceneBgm(track: BgmTrack | null) {
    const enabled = useBgmPreference(state => state.enabled);
    const playerRef = useRef<HTMLAudioElement | null>(null);

    useEffect(() => {
        // OFFにしたら再生と自動再生待ちを両方解除し、次の操作で曲が再開しないようにする。
        if (!enabled || !track) return;

        const player = playerRef.current ??= new Audio();
        player.loop = true;
        player.volume = 0.35;
        player.src = `/assets/sound/bgm/${track}.mp3`;

        // 直接 /world を開いて自動再生が制限された場合も、最初のクリックやキー操作で開始する。
        const gestures = new AbortController();
        function start() {
            if (!player.paused || player.error) return;
            void player.play().then(() => gestures.abort()).catch((error: DOMException) => {
                if (!gestures.signal.aborted && error.name !== 'NotAllowedError' && error.name !== 'AbortError') {
                    console.warn(`BGM「${track}」を再生できませんでした。`, error);
                }
            });
        }
        document.addEventListener('click', start, { capture: true, signal: gestures.signal });
        document.addEventListener('keydown', start, { capture: true, signal: gestures.signal });
        start();

        return () => {
            gestures.abort();
            player.pause();
            player.removeAttribute('src');
            player.load(); // 離脱・曲変更時には、前の曲のストリーミングも止める。
        };
    }, [track, enabled]);
}
