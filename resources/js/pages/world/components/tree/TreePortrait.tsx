import {useEffect, useRef, useState} from 'react';
import {readSpiritTreeGrowth, treeAtLevel} from '../../map/spiritTreeGrowth';

export default function TreePortrait({level}: {level:number}) {
    // 地図と同じ代替モデルを使う。表示名には代替元でなく実際の成長段階を用いる。
    const stage = treeAtLevel(readSpiritTreeGrowth(), level);
    if (!stage?.url || !stage.modelStage) return null;
    return <Portrait key={stage.url} name={stage.name} stage={stage.modelStage} url={stage.url}/>;
}

function Portrait({name, stage, url}: {name:string; stage:number; url:string}) {
    const canvas = useRef<HTMLCanvasElement>(null);
    const [ready, setReady] = useState(false);
    useEffect(() => {
        const node = canvas.current;
        if (!node || !window.WebGL2RenderingContext) return;
        const controller = new AbortController();
        const {signal} = controller;
        // 3Dの初回描画までは村詳細の透過画像を残し、描画環境を失った場合も同じ画像に戻す。
        function fallback() {
            if (signal.aborted) return;
            setReady(false);
            controller.abort();
        }
        node.addEventListener('webglcontextlost', fallback, {signal});
        void import('./renderTreePortrait.js').then(({renderTreePortrait}) => {
            if (!signal.aborted) return renderTreePortrait(node, url, signal, () => setReady(true), fallback);
        }).catch(fallback);
        return () => controller.abort();
    }, [url]);

    return <div className="relative size-full" role="img" aria-label={'精霊樹・'+name}>
        <canvas aria-hidden="true" ref={canvas} className="absolute inset-0 size-full" style={{visibility:ready ? 'visible' : 'hidden'}}/>
        {!ready && <img alt="" className="size-full object-contain" src={'/assets/images/trees/stage-'+stage+'.webp'}/>}
    </div>;
}
