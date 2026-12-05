import { useEffect, useRef, useState } from 'react';
import * as maplibregl from 'maplibre-gl';
import 'maplibre-gl/dist/maplibre-gl.css';
import { cellToBoundary } from 'h3-js';
import { MAP_PITCH, MAP_STYLE_URL, MAP_ZOOM } from '../pages/world/map/config';
import { createWorldModelLayer } from '../pages/world/map/worldModelLayer';
import type { createTreeSamples } from './spiritTreeSamples';

type Sample = ReturnType<typeof createTreeSamples>[number];

function frameSamples(map: maplibregl.Map, samples: Sample[], duration: number) {
    const bounds = new maplibregl.LngLatBounds();
    for (const sample of samples) {
        for (const corner of cellToBoundary(sample.hexId, true)) bounds.extend(corner);
    }
    map.fitBounds(bounds, { padding: 44, maxZoom: MAP_ZOOM, bearing: 0, pitch: MAP_PITCH, duration });
}

export default function TreeSizePreview({ samples }: { samples: Sample[] }) {
    const container = useRef<HTMLDivElement>(null);
    const mapRef = useRef<maplibregl.Map | null>(null);
    const [stage, setStage] = useState(0);
    const [selected, setSelected] = useState<Sample | null>(null);
    const [notice, setNotice] = useState('');

    useEffect(() => {
        if (!container.current) return;
        let map: maplibregl.Map;
        try {
            map = new maplibregl.Map({ container: container.current, style: MAP_STYLE_URL,
                center: [135.52, 34.68], zoom: 12, pitch: MAP_PITCH, minZoom: 9, maxZoom: 16 });
        } catch {
            setNotice('3D地図を起動できませんでした。ブラウザのグラフィック設定をご確認ください。');
            return;
        }
        mapRef.current = map;
        frameSamples(map, samples, 0);
        map.addControl(new maplibregl.NavigationControl(), 'top-right');
        const byLevel = new Map(samples.map(sample => [sample.level, sample]));
        const labels: maplibregl.Marker[] = [];
        let usingFallback = false;
        map.on('error', () => {
            if (usingFallback || map.getStyle()?.layers) return;
            usingFallback = true;
            setNotice('背景地図を取得できないため、セルと精霊樹のみ表示しています。');
            map.setStyle({ version: 8, sources: {}, layers: [
                { id: 'paper', type: 'background', paint: { 'background-color': '#ece9de' } },
            ] });
        });
        // 背景タイルの読み込み完了を待たず、セルと3Dモデルを準備する。
        map.once('style.load', () => {
            map.addSource('samples', { type: 'geojson', data: { type: 'FeatureCollection',
                features: samples.map(sample => ({ type: 'Feature', properties: { level: sample.level },
                    geometry: { type: 'Polygon', coordinates: [cellToBoundary(sample.hexId, true)] } })) } });
            map.addLayer({ id: 'sample-cells', type: 'fill', source: 'samples',
                paint: { 'fill-color': '#609579', 'fill-opacity': 0.26 } });
            map.addLayer({ id: 'sample-outlines', type: 'line', source: 'samples',
                paint: { 'line-color': '#396b53', 'line-width': 1.5 } });
            // 全体表示でも比較できるよう、設定画面ではズーム下限だけを外す。
            const models = createWorldModelLayer(map, { treeMinZoom: 0, growth: samples });
            map.addLayer(models);
            models.setTrees(samples);
            for (const sample of samples) {
                const element = document.createElement('span');
                element.textContent = `${sample.name}・${sample.size}`;
                element.className = 'pointer-events-none rounded bg-white/90 px-1 text-[11px] text-slate-900 shadow-sm';
                const south = cellToBoundary(sample.hexId, true).reduce((a, b) => a[1] < b[1] ? a : b);
                labels.push(new maplibregl.Marker({ element, anchor: 'top' }).setLngLat(south).addTo(map));
            }
            map.on('click', 'sample-cells', event => {
                const sample = byLevel.get(Number(event.features?.[0]?.properties.level));
                if (sample) {
                    setSelected(sample);
                    models.pulseTree(sample.hexId);
                }
            });
            map.on('mouseenter', 'sample-cells', () => { map.getCanvas().style.cursor = 'pointer'; });
            map.on('mouseleave', 'sample-cells', () => { map.getCanvas().style.cursor = ''; });
        });
        return () => {
            labels.forEach(label => label.remove());
            map.remove();
            mapRef.current = null;
        };
    }, [samples]);

    function showStage(next: number) {
        setStage(next);
        setSelected(null);
        if (mapRef.current) frameSamples(mapRef.current, samples.filter(s => !next || s.stage === next), 450);
    }
    const visibleSamples = samples.filter(s => !stage || s.stage === stage);
    return <main className="flex h-dvh flex-col bg-stone-50 text-stone-900">
        <header className="flex flex-wrap items-center justify-between gap-2 border-b border-stone-200 bg-white px-4 py-3">
            <h1 className="text-lg font-semibold">精霊樹のサイズ比較</h1>
            <a href="/settings" className="text-sm underline">設定に戻る</a>
        </header>
        <div className="flex min-h-0 flex-1 flex-col-reverse md:flex-row">
            <aside className="flex max-h-[35dvh] flex-col gap-3 overflow-y-auto bg-white p-4 md:max-h-none md:w-72">
                <label className="flex items-center gap-3 text-sm">表示範囲
                    <select className="flex-1 rounded border border-stone-300 p-2" value={stage}
                        onChange={event => showStage(Number(event.target.value))}>
                        <option value={0}>大阪市・全22パターン</option>
                        {samples.filter(s => s.size === '小').map(s =>
                            <option key={s.stage} value={s.stage}>Stage {s.stage}　{s.name}</option>)}
                    </select>
                </label>
                <p className="text-xs leading-relaxed text-stone-600">寸法はモデルの最も長い辺です。一覧を選ぶと同じ倍率で比較できます。</p>
                <ul className="divide-y divide-stone-200">{visibleSamples.map(s =>
                    <li key={s.level}><button type="button" aria-pressed={selected?.level === s.level}
                        className="flex w-full items-center justify-between rounded px-2 py-2 text-left hover:bg-stone-100 aria-pressed:bg-emerald-50"
                        onClick={() => {
                            setSelected(s);
                            mapRef.current?.easeTo({ center: s.center, zoom: MAP_ZOOM, pitch: MAP_PITCH, duration: 400 });
                        }}>
                        <span>{s.name}・{s.size}<small className="block text-stone-600">{s.levels}</small></span>
                        <span className="text-right text-sm tabular-nums">{s.meters} m
                            {s.modelStage !== s.stage && <small className="block text-amber-800">
                                {s.modelName ? `${s.modelName}で代用` : 'モデル未登録'}</small>}
                        </span>
                    </button></li>)}</ul>
            </aside>
            <section aria-label="大阪市の精霊樹比較マップ" className="relative min-h-0 flex-1">
                {/* 親が配置と寸法を決める。MapLibreが子にposition: relativeを付けても高さを保つ。 */}
                <div className="absolute inset-0">
                    <div ref={container} className="h-full w-full" />
                </div>
                <button type="button" onClick={() => showStage(0)}
                    className="absolute left-3 top-3 rounded border border-stone-200 bg-white px-3 py-2 text-sm shadow">全体に戻る</button>
                {notice && <p role="status" className="absolute left-3 right-14 top-16 rounded bg-white p-2 text-sm">{notice}</p>}
                {selected && <p aria-live="polite" className="pointer-events-none absolute bottom-8 left-3 rounded bg-white/95 px-3 py-2 text-sm shadow">
                    <strong>{selected.name}・{selected.size}</strong>　{selected.levels}　{selected.meters} m
                    {selected.modelStage !== selected.stage && <span>（{selected.modelName ? `${selected.modelName}で代用` : 'モデル未登録'}）</span>}
                </p>}
            </section>
        </div>
    </main>;
}

