import axios from 'axios';
import * as maplibregl from 'maplibre-gl';
import { useEffect, useRef, useState } from 'react';
import { MAP_MAX_ZOOM, MAP_STYLE_URL, MAP_ZOOM } from '../../map/config';
import { groundColors, residentGrounds, type HuntingGround } from '../../map/residentGrounds';
import SocialDialog from './SocialDialog';

type Survey = ReturnType<typeof residentGrounds>;
const source = 'resident-grounds';
const colors: maplibregl.ExpressionSpecification = ['case', ['get', 'mastered'], groundColors.mastered, groundColors.visited];

// 狩場の二つの状態だけを表示する。ワールドの地形・村旗・妖精の選択レイヤーは流用しない。
function drawGrounds(map: maplibregl.Map, survey: Survey) {
    map.addSource(source, { type: 'geojson', data: survey.data });
    map.addLayer({
        id: 'ground-cells', type: 'fill', source, minzoom: 10,
        filter: ['==', '$type', 'Polygon'],
        paint: { 'fill-color': colors, 'fill-opacity': 0.76 },
    });
    map.addLayer({
        id: 'ground-outline', type: 'line', source, minzoom: 10,
        filter: ['==', '$type', 'Polygon'],
        paint: { 'line-color': ['case', ['get', 'mastered'], '#a4530a', '#085c63'], 'line-width': 1.3 },
    });
    // 広域ではマスが数pxになる。重なったときは金の点が見えるよう優先する。
    map.addLayer({
        id: 'ground-dots', type: 'circle', source, maxzoom: 10,
        filter: ['==', '$type', 'Point'],
        layout: { 'circle-sort-key': ['case', ['get', 'mastered'], 1, 0] },
        paint: { 'circle-color': colors, 'circle-radius': 4, 'circle-stroke-color': '#fffaf0', 'circle-stroke-width': 1 },
    });
}

function GroundCanvas({ survey, retry }: { survey: Survey; retry: () => void }) {
    const container = useRef<HTMLDivElement>(null);
    const mapRef = useRef<maplibregl.Map | null>(null);
    const [status, setStatus] = useState<'loading' | 'ready' | 'failed'>('loading');

    useEffect(() => {
        const node = container.current;
        if (!node) return;
        // 地図は手帳から開いたときだけ作成し、ワールドの中心やズームを変えない。
        let map: maplibregl.Map;
        try {
            map = new maplibregl.Map({
                container: node, style: MAP_STYLE_URL, bounds: survey.bounds,
                fitBoundsOptions: { padding: 32, maxZoom: MAP_ZOOM },
                maxZoom: MAP_MAX_ZOOM, dragRotate: false, touchPitch: false, pitchWithRotate: false,
            });
        } catch {
            setStatus('failed');
            return;
        }
        mapRef.current = map;
        const resize = new ResizeObserver(() => map.resize());
        resize.observe(node);
        const deadline = window.setTimeout(() => setStatus('failed'), 20000);
        const load = () => {
            window.clearTimeout(deadline);
            try {
                drawGrounds(map, survey);
                setStatus('ready');
            } catch {
                setStatus('failed');
            }
        };
        map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'top-right');
        map.on('load', load);
        return () => {
            window.clearTimeout(deadline);
            resize.disconnect();
            map.off('load', load);
            map.remove();
            mapRef.current = null;
        };
    }, [survey]);

    return <>
        <div className="relative isolate h-[clamp(14rem,52dvh,30rem)] overflow-hidden rounded-lg border border-amber-900/20 bg-[#f2ead5]">
            {/* MapLibreがコンテナを相対配置にしても、ダイアログ内で描画領域の高さを確保する。 */}
            <div ref={container} className="size-full" role="region" aria-label="選択した収穫方法の狩場の地図"/>
            {status !== 'ready' && <div className="absolute inset-0 grid place-content-center gap-2 bg-amber-50/90 p-4 text-center">
                {status === 'loading' ? <p role="status">地図を準備しています…</p> : <>
                    <p role="alert">地図を表示できませんでした。</p>
                    <button type="button" className="py-2 underline" onClick={retry}>再読み込み</button>
                </>}
            </div>}
        </div>
        <div className="mt-2 flex flex-wrap items-center justify-between gap-2">
            <p className="text-xs text-stone-600">極めた狩場も訪問総数に含まれます。</p>
            <button type="button" disabled={status !== 'ready'} className="rounded border border-amber-900/20 bg-amber-50 px-3 py-2 text-xs disabled:opacity-50"
                onClick={() => mapRef.current?.fitBounds(survey.bounds, { padding: 32, maxZoom: MAP_ZOOM, duration: 0 })}>
                全体を表示
            </button>
        </div>
    </>;
}

// 地図を開いている間だけ、方法別に取得済みの結果を保持する。座標やGPS履歴を永続化しない。
const methods = { fairy: '妖精の遠征', gps: 'GPS収穫' };
type Method = keyof typeof methods;
export default function ResidentGroundMap({ id, name, own, close }: { id: number; name: string; own: boolean; close: () => void }) {
    const [method, setMethod] = useState<Method>('fairy');
    const [maps, setMaps] = useState<Partial<Record<Method, Survey>>>({});
    const survey = maps[method];
    const [failed, setFailed] = useState(false);
    const [revision, setRevision] = useState(0);
    const retry = () => { setMaps(prev => ({ ...prev, [method]: undefined })); setFailed(false); setRevision(n => n + 1); };

    useEffect(() => {
        // ログイン中の自分と、今手帳を開いている村民を区別する。
        if (survey) return;
        const controller = new AbortController();
        axios.get<{ grounds: HuntingGround[] }>(`/api/world/users/${id}/hunting-grounds`, {
            signal: controller.signal, loadingScope: false, params: { source: method },
        }).then(({ data }) => {
            if (controller.signal.aborted) return;
            const result = residentGrounds(data.grounds);
            if (result.visited !== data.grounds.length) setFailed(true);
            else setMaps(prev => ({ ...prev, [method]: result }));
        }).catch(() => {
            if (!controller.signal.aborted) setFailed(true);
        });
        return () => controller.abort();
    }, [id, method, revision, survey]);

    return <SocialDialog title="狩場の地図" close={close}>
        <h3 className="mb-2 break-words font-semibold text-amber-950">{name}さんの探索実績</h3>
        {own && <div className="mb-3 grid grid-cols-2 gap-2" role="group" aria-label="収穫方法">
            {(Object.keys(methods) as Method[]).map(key => <button type="button" key={key} aria-pressed={method === key}
                className="min-h-11 rounded-md border border-amber-800/30 bg-amber-50/50 aria-pressed:bg-[#214c42] aria-pressed:text-white"
                onClick={() => { if (key !== method) { setFailed(false); setMethod(key); } }}>
                {methods[key]}{key === 'gps' && <span className="ml-1 text-xs">本人のみ</span>}
            </button>)}
        </div>}
        {failed ? <p role="alert">狩場の記録を取得できませんでした。 <button type="button" className="py-2 underline" onClick={retry}>再読み込み</button></p>
            : !survey ? <p role="status">狩場の記録を読み込んでいます…</p>
            : !survey.visited ? <p className="rounded-lg bg-amber-50/70 px-4 py-8 text-center">
                {method === 'gps' ? 'まだGPSで収穫したマスはありません。' : 'まだ妖精が収穫した狩場はありません。'}
            </p>
            : <>
                <div className="mb-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs sm:text-sm">
                    <span className="flex items-center gap-1"><i aria-hidden="true" className="size-3.5 rounded-sm" style={{ backgroundColor: groundColors.visited }}/>
                        訪れた狩場 <b className="tabular-nums">{survey.visited.toLocaleString('ja-JP')}</b>か所</span>
                    <span className="flex items-center gap-1"><i aria-hidden="true" className="size-3.5 rounded-sm" style={{ backgroundColor: groundColors.mastered }}/>
                        うち極めた狩場 <b className="tabular-nums">{survey.mastered.toLocaleString('ja-JP')}</b>か所</span>
                </div>
                <GroundCanvas key={method} survey={survey} retry={retry}/>
            </>}
    </SocialDialog>;
}
