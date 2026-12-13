import {useEffect, useEffectEvent, useRef, useState} from 'react';
import * as maplibregl from 'maplibre-gl';
import 'maplibre-gl/dist/maplibre-gl.css';
import workerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?worker&url';
import {latLngToCell, cellToBoundary, gridDisk, cellToLatLng, polygonToCells} from 'h3-js';
import { MAP_STYLE_URL } from '@/pages/world/map/config';

maplibregl.setWorkerUrl(workerUrl);
const VILLAGES_URL = '/settings/api/villages';

const CENTER = {lng: 135.456119, lat: 34.52478};
const H3_RESOLUTION = 8;

//型エイリアス
type RegisteredVillage = {
    hex_id: string;
    terrain_code: string;
    terrain_name: string;
    terrain_color: string;
    name?: string;
    // 入村の判定結果と、判定のもとになった2つの列を分けて表示する。
    is_developable: boolean;
    terrain_is_developable: boolean | null;
    is_developable_override: boolean | null;
    disable_reason: string | null;
};

type Props = {
    prefectures: { id: number; name: string }[];
    terrains: { code: string; name: string; is_developable: boolean | null }[];
};

export default function VillageMapEditor({ prefectures, terrains }: Props) {
    const mapContainer = useRef<HTMLDivElement>(null);
    const mapRef = useRef<maplibregl.Map | null>(null);

    const [selectedHexes, setSelectedHexes] = useState<Set<string>>(new Set());
    // ★ hex_id をキーにした Map で管理すると扱いやすい
    const [registeredVillages, setRegisteredVillages] = useState<Map<string, RegisteredVillage>>(new Map());

    const [prefId, setPrefId] = useState(prefectures.find(p => p.id === 27)?.id ?? prefectures[0]?.id);
    const [terrainCode, setTerrainCode] = useState(terrains.find(t => t.code === 'plain')?.code ?? terrains[0]?.code);
    const [loaded, setLoaded] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const [bulk, setBulk] = useState(false);
    const [menu, setMenu] = useState<{hex: string; x: number; y: number} | null>(null);
    const village = menu ? registeredVillages.get(menu.hex) : undefined;
    // 継承中は地形と逆の値だけ、上書き中は地形に戻す操作だけを提示する。
    const nextValue = village?.is_developable_override === null ? !village.is_developable : null;
    // 村の上書き解除で入村可のままになる場合や、入村可に戻す操作は妨げない。
    const disableReason = village?.is_developable && !(nextValue ?? village.terrain_is_developable)
        ? village.disable_reason : null;
    // 地形の一括変更では、村独自の上書きは維持される。対象外のマスを選択解除できるように示す。
    const bulkConflict = bulk && !terrains.find(t => t.code === terrainCode)?.is_developable
        ? [...selectedHexes].map(hex => registeredVillages.get(hex)).find(cell =>
            cell?.is_developable && cell.is_developable_override === null && cell.disable_reason)
        : undefined;
    const [message, setMessage] = useState('');

    // 地図への登録は一度だけにし、クリック時点の編集モードと最新の村一覧を参照する。
    const selectCell = useEffectEvent((hex: string, point: maplibregl.Point) => {
        if (!loaded || saving) return;
        setError('');
        setMessage('');
        if (!bulk) {
            setMenu(registeredVillages.has(hex) ? {hex, x: point.x, y: point.y} : null);
            if (!registeredVillages.has(hex)) setMessage('未登録のマスです。「登録・削除」で登録できます。');
            return;
        }
        // 登録済みセルも選択できるので、地形の更新と削除に同じ選択操作を使える。
        setSelectedHexes(previous => {
            const next = new Set(previous);
            if (next.has(hex)) next.delete(hex);
            else next.add(hex);
            return next;
        });
    });

    useEffect(() => {
        if (!mapContainer.current || mapRef.current) return;

        const controller = new AbortController();
        const map = new maplibregl.Map({
            container: mapContainer.current,
            style: MAP_STYLE_URL,
            center: [CENTER.lng, CENTER.lat],
            zoom: 13,
            pitch: 30,
            bearing: -15,
            doubleClickZoom: false,
            minZoom: 10,
            maxZoom: 14,
            dragRotate: false,
            touchPitch: false,
        });

        map.on('load', () => {

            // --- 2. 画面全体の薄いハニカム線 ---
            map.addSource('bg-grid', {
                type: 'geojson',
                data: {type: 'FeatureCollection', features: []}
            });
            map.addLayer({
                id: 'bg-grid-line',
                type: 'line',
                source: 'bg-grid',
                minzoom: H3_RESOLUTION + 3, // ★フリーズ防止（ズーム13未満では線を消す）
                paint: {'line-color': '#34d399', 'line-width': 0.5, 'line-opacity': 1}
            });

            // 画面が動くたびに「見えている範囲」のマス目だけを計算して更新
            const updateBgGrid = () => {
                if (map.getZoom() < H3_RESOLUTION + 3) return;

                const bounds = map.getBounds(); //画面の四隅の座標をとる
                //取った枠の情報から座標を順番に引っ張り出して、四角形の図形データを作ってる。閉じるために最後に最初の引数をセット。
                const poly = [
                    [bounds.getWest(), bounds.getNorth()],
                    [bounds.getEast(), bounds.getNorth()],
                    [bounds.getEast(), bounds.getSouth()],
                    [bounds.getWest(), bounds.getSouth()],
                    [bounds.getWest(), bounds.getNorth()]
                ];

                // 画面の四隅のポリゴン内にあるハニカムを取得
                const hexes = polygonToCells([poly], H3_RESOLUTION, true);

                const features = hexes.map(hex => {
                    const bound = cellToBoundary(hex, true);
                    bound.push([...bound[0]]);
                    return {
                        type: 'Feature' as const,
                        // 背景と選択枠は登録済みの村と違い、表示用の属性を持たない。
                        properties: {},
                        geometry: {type: 'Polygon' as const, coordinates: [bound]}
                    };
                });

                const source = map.getSource('bg-grid') as maplibregl.GeoJSONSource;
                if (source) source.setData({type: 'FeatureCollection', features});
            };
            map.on('moveend', updateBgGrid);
            updateBgGrid(); // 初回描画

            // --- 登録済みマス（青）のレイヤー ---
            map.addSource('registered-hex', {
                type: 'geojson',
                data: {type: 'FeatureCollection', features: []},
            });
            map.addLayer({
                id: 'registered-hex-fill',
                type: 'fill-extrusion',
                source: 'registered-hex',
                paint: {
                    // 固定の '#3b82f6' から、プロパティの color を取得するように変更
                    'fill-extrusion-color': ['get', 'color'],
                    'fill-extrusion-height': 100,      // 柱の高さ（メートル）
                    'fill-extrusion-opacity': 0.4
                },
            });

            //
            // map.addLayer({
            //     id: 'registered-hex-border',
            //     type: 'line',
            //     source: 'registered-hex',
            //     paint: {
            //         'line-color': '#ffffff', // 白い細線で区切る
            //         'line-width': 0.5,
            //         'line-opacity': 1,
            //     },
            // });

            // --- 選択中マス（緑）のレイヤー ---
            map.addSource('selected-hex', {
                type: 'geojson',
                data: {type: 'FeatureCollection', features: []},
            });
            map.addLayer({
                id: 'selected-hex-fill',
                type: 'fill',
                source: 'selected-hex',
                paint: {'fill-color': '#ef4444', 'fill-opacity': 0.4}, // 緑
            });

            // ★ --- 登録済みマスの文字（シンボルレイヤー） ---
            map.addLayer({
                id: 'registered-hex-label',
                type: 'symbol',
                source: 'registered-hex',
                layout: {
                    'text-field': ['get', 'label'], // properties.label を表示
                    'text-size': [
                        'interpolate',
                        ['linear'],
                        ['zoom'],
                        11, 0,  // ズーム12のときは 11px
                        12, 10,  // ズーム12のときは 11px
                        14, 16   // ズーム14のときは 16px（寄った時）
                    ],
                    'text-anchor': 'center',
                    'text-allow-overlap': true, // 他の文字と被っても消さない
                },
                paint: {
                    'text-color': '#ffffff',
                    'text-halo-color': '#64748b', // 読みやすいように縁取り
                    'text-halo-width': 1,
                }
            });

            // クリックイベント
            map.on('click', (e) => {
                const {lng, lat} = e.lngLat;
                // 高さのあるマスの縁では、地表の緯度経度より手前に見えている村を優先する。
                const hit = map.queryRenderedFeatures(e.point, {layers: ['registered-hex-fill']})[0];
                selectCell(hit?.properties.hex_id ?? latLngToCell(lat, lng, H3_RESOLUTION), e.point);
            });
            map.on('movestart', () => setMenu(null));
            void fetchRegisteredHexes(controller.signal);
        });

        mapRef.current = map;

        return () => {
            controller.abort();
            if (mapRef.current) {
                mapRef.current.remove();
                mapRef.current = null;
            }
        };
    }, []);

    // 登録データが変わったら再描画
    useEffect(() => {
        updateRegisteredHexSource();
    }, [registeredVillages]);

    // 選択中のStateが変化したらマップを再描画
    useEffect(() => {
        // 一括編集の選択は保持し、入村設定中は対象の1マスだけを強調する。
        updateHexSource('selected-hex', bulk ? selectedHexes : new Set(menu ? [menu.hex] : []));
    }, [selectedHexes, bulk, menu]);

    // useEffect(() => {
    //     if (!prefectures) return;
    // }, [prefectures]);


    // 1. 初回マウント時にDBから登録済みマスを取得する想定の関数
    const fetchRegisteredHexes = async (signal: AbortSignal) => {
        try {
            const res = await fetch(VILLAGES_URL, {signal, headers: {Accept: 'application/json'}});
            if (!res.ok) throw new Error('登録済みの村を取得できませんでした。');
            const data: RegisteredVillage[] = await res.json();
            if (signal.aborted) return;
            setRegisteredVillages(new Map(data.map(item => [item.hex_id, item])));
            setLoaded(true);
        } catch {
            if (!signal.aborted) setError('登録済みの村を取得できませんでした。ページを再読み込みしてください。');
        }
    };


    // 描画更新用の共通関数
    const updateHexSource = (sourceId: string, hexSet: Set<string>) => {
        const map = mapRef.current;
        if (!map) return;
        const source = map.getSource(sourceId) as maplibregl.GeoJSONSource;
        if (!source) return;

        const features = Array.from(hexSet).map((hex) => {
            const boundary = cellToBoundary(hex, true);
            const first = boundary[0];
            const last = boundary[boundary.length - 1];
            if (first[0] !== last[0] || first[1] !== last[1]) {
                boundary.push([...first]);
            }
            return {
                type: 'Feature' as const,
                properties: {},
                geometry: {type: 'Polygon' as const, coordinates: [boundary]},
            };
        });
        source.setData({type: 'FeatureCollection', features});
    };


    // 保存値の正規化はサーバーで行い、応答が来た村だけを置き換える。
    const saveDevelopability = async (target: RegisteredVillage, value: boolean | null) => {
        if (saving || disableReason) return;
        setSaving(true);
        setError('');
        setMessage('');
        try {
            const response = await fetch(`${VILLAGES_URL}/${target.hex_id}/developability`, {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json', Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
                },
                body: JSON.stringify({is_developable: value === null ? null : Number(value)}),
            });
            if (!response.ok) {
                // 一覧取得後に入村・駐屯が発生した場合は、サーバーが拒否した理由を表示する。
                const body = response.status === 409 ? await response.json().catch(() => null) : null;
                throw new Error(body?.message ?? (response.status === 404
                    ? '村または地形が見つかりません。再読み込みしてください。' : '入村設定を保存できませんでした。'));
            }
            const result: RegisteredVillage = await response.json();
            setRegisteredVillages(previous => new Map(previous).set(target.hex_id, {...target, ...result}));
            setMessage('入村設定を保存しました。');
        } catch (error) {
            setError(error instanceof Error ? error.message : '入村設定を保存できませんでした。');
        } finally {
            setSaving(false);
        }
    };

    // DB保存処理
    // 保存処理
    const handleSave = async (mode: 'save' | 'delete') => {
        if (!loaded || saving || selectedHexes.size === 0) return;
        if (mode === 'save' && bulkConflict) return;

        // 今回選択されたHexリスト
        const selectedHexList = [...selectedHexes].filter(hex => mode === 'save' || registeredVillages.has(hex));
        if (selectedHexList.length === 0) return;
        if (mode === 'delete' && !window.confirm(`登録済みの村を ${selectedHexList.length} 件削除しますか？`)) return;

        // ★ 保存時のみ：各Hexの周囲6マスの候補ペアを作る [自身, 隣接マス]
        let neighborPairs: [string, string][] = [];
        if (mode === 'save') {
            selectedHexList.forEach(hex => {
                const disk = gridDisk(hex, 1);
                disk.forEach(nHex => {
                    if (nHex !== hex) {
                        neighborPairs.push([hex, nHex]);
                    }
                });
            });
        }

        const payload = {
            prefecture_id: prefId,
            terrain_code: terrainCode,
            villages: selectedHexList.map(hex => {
                const [lat, lng] = cellToLatLng(hex);
                return {hex_id: hex, latitude: lat, longitude: lng};
            }),
            neighbors: neighborPairs, // ★ 隣接ペアの候補配列を送る
            mode: mode
        };

        setSaving(true);
        setError('');
        try {
            const res = await fetch(VILLAGES_URL, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json', // ★ LaravelからJSONでエラーを受け取る
                    'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
                },
                body: JSON.stringify(payload),
            });
            if (!res.ok) {
                const body = await res.json().catch(() => null);
                throw new Error(body?.message ?? '村を保存・削除できませんでした。');
            }
            const data: RegisteredVillage[] = await res.json();
            setRegisteredVillages(new Map(data.map(item => [item.hex_id, item])));
            setSelectedHexes(new Set());
        } catch (error) {
            setError(error instanceof Error ? error.message : '村を保存・削除できませんでした。');
        } finally {
            setSaving(false);
        }
    };

    // 登録済み hex の描画更新（propertiesに label を含める）
    const updateRegisteredHexSource = () => {
        const map = mapRef.current;
        if (!map) return;
        const source = map.getSource('registered-hex') as maplibregl.GeoJSONSource;
        if (!source) return;

        const features = Array.from(registeredVillages.values()).map((village) => {
            const boundary = cellToBoundary(village.hex_id, true);
            const first = boundary[0];
            const last = boundary[boundary.length - 1];
            if (first[0] !== last[0] || first[1] !== last[1]) {
                boundary.push([...first]);
            }
            return {
                type: 'Feature' as const,
                properties: {
                    hex_id: village.hex_id,
                    // 表示したい文字（村名があれば村名、なければ地形名など）
                    label: (village.name || village.terrain_name || village.terrain_code)
                        + (village.is_developable_override === null ? '' : village.is_developable ? '［入村可］' : '［入村不可］'),
                    color: village.terrain_color,
                },
                geometry: {type: 'Polygon' as const, coordinates: [boundary]},
            };
        });
        source.setData({type: 'FeatureCollection', features});
    };

    return (
        <div className="relative w-screen h-dvh" onKeyDown={e => { if (e.key === 'Escape') setMenu(null); }}>
            <div ref={mapContainer} className="w-full h-full"/>
            <div className="absolute top-4 left-4 flex flex-col space-y-3 z-10">
                <a href="/settings"
                      className="w-fit px-4 py-2 bg-white text-gray-700 text-sm font-semibold rounded shadow">
                    ← 設定に戻る
                </a>
                <div className="bg-white/90 p-4 rounded-lg shadow-lg border border-gray-100">
                    {/* 一括操作は明示的に切り替えた場合に限る。 */}
                    <h1 className="sr-only">村の設定</h1>
                    <div className="flex gap-1 rounded-lg bg-stone-100 p-1 text-sm">
                        {['入村設定', '登録・削除'].map((label, i) => (
                            <button key={label} type="button" aria-pressed={bulk === (i === 1)} disabled={saving}
                                className="flex-1 rounded-md px-3 py-2 whitespace-nowrap cursor-pointer aria-pressed:bg-[#6b513b] aria-pressed:text-white"
                                onClick={() => { setBulk(i === 1); setMenu(null); setError(''); setMessage(''); }}>
                                {label}
                            </button>
                        ))}
                    </div>
                    {!bulk && !error && <p role="status" className="mt-2 max-w-56 text-sm text-stone-700">
                        {saving ? '保存中…' : message || (loaded ? '村のマスを選んでください。' : '村を読み込み中…')}
                    </p>}
                    <div hidden={!bulk} className="mt-3">

                    {/* 都道府県セレクト */}
                    <select
                        value={prefId}
                        aria-label="都道府県"
                        onChange={e => setPrefId(Number(e.target.value))}
                        className="mb-[10px] w-full p-[5px] border rounded bg-white"
                    >
                        {prefectures?.map(p => (
                            <option key={p.id} value={p.id}>{p.name}</option>
                        ))}
                    </select>

                    <select
                        value={terrainCode}
                        aria-label="地形"
                        onChange={e => { setTerrainCode(e.target.value); setError(''); }}
                        className="mb-[10px] w-full p-[5px] border rounded bg-white"
                    >
                        {terrains?.map(t => (
                            <option key={t.code} value={t.code}>{t.name}</option>
                        ))}
                    </select>

                    <div className="text-sm text-gray-600 mb-2">
                        <span
                            className="inline-block w-3 h-3 bg-blue-500 mr-1"></span>登録済み({registeredVillages.size})<br/>
                        <span className="inline-block w-3 h-3 bg-emerald-500 mr-1"></span>選択中 ({selectedHexes.size})
                    </div>

                    <ul className="mt-2 flex gap-[5px] w-full [&_button]:cursor-pointer">
                        <li>
                            <button
                                className="px-[10px] py-[2px] bg-blue-600 text-white font-bold rounded hover:bg-blue-700 disabled:bg-gray-400"
                                onClick={() => handleSave("save")}
                                disabled={!loaded || saving || selectedHexes.size === 0 || !prefId || !terrainCode || !!bulkConflict}
                            >保存
                            </button>
                        </li>
                        <li>
                            <button
                                className="px-[10px] py-[2px] bg-rose-600 text-white font-bold rounded hover:bg-rose-700 disabled:bg-gray-400"
                                onClick={() => handleSave("delete")}
                                disabled={!loaded || saving || ![...selectedHexes].some(hex => registeredVillages.has(hex))}
                            >削除
                            </button>
                        </li>
                    </ul>
                    {bulkConflict && <p role="status" className="mt-2 max-w-56 text-sm text-rose-800">
                        {bulkConflict.name || bulkConflict.terrain_name}（{bulkConflict.hex_id}）<br/>
                        {bulkConflict.disable_reason} このマスの選択を解除するか、地形を変更してください。
                    </p>}
                    </div>
                    {error && <p role="alert" className="mt-2 max-w-xs text-sm text-rose-700">{error}</p>}

                </div>
            </div>
            {/* 画面端でも操作が収まるようにし、地図を動かしたらメニューを閉じる。 */}
            {menu && village && <section aria-label="選択した村の入村設定"
                className="absolute z-20 w-[min(18rem,95vw)] max-h-[95dvh] overflow-auto rounded-2xl border border-[#d8b77e] bg-[#fffaf0] p-4 text-[#513c2c] shadow-xl"
                style={{left: `clamp(2.5vw, calc(${menu.x}px - 9rem), 97.5vw - 18rem)`,
                    top: `clamp(2.5dvh, ${menu.y + 12}px, 97.5dvh - 16rem)`}}>
                <button type="button" aria-label="閉じる" className="absolute top-0 right-0 size-11 cursor-pointer text-xl"
                    onClick={() => setMenu(null)}>×</button>
                <h2 className="wrap-anywhere pr-7 font-bold">{village.name || village.terrain_name}</h2>
                <div className="mt-1 flex items-center justify-between text-xs">
                    <span className="text-stone-500">{village.hex_id}</span>
                    <strong className={village.is_developable ? 'text-emerald-800' : 'text-rose-800'}>
                        {village.is_developable ? '入村可' : '入村不可'}
                    </strong>
                </div>
                <dl className="my-3 grid grid-cols-[1fr_auto] gap-1 border-y border-[#ead6b0] py-2 text-sm">
                    <dt>地形{village.name && `（${village.terrain_name}）`}</dt>
                    <dd className="text-right">{village.terrain_is_developable === null ? '未設定' : village.terrain_is_developable ? '1・可' : '0・不可'}</dd>
                    <dt>村の設定</dt>
                    <dd className="text-right">{village.is_developable_override === null ? 'NULL・地形を継承' : village.is_developable_override ? '1・可' : '0・不可'}</dd>
                </dl>
                <button type="button" disabled={saving || !!disableReason} aria-describedby="village-change-status"
                    onClick={() => saveDevelopability(village, nextValue)}
                    className="w-full cursor-pointer rounded-full border border-[#c9a56a] bg-[#6b513b] px-3 py-3 text-sm font-bold text-white shadow-sm enabled:hover:bg-[#806349] disabled:cursor-not-allowed disabled:opacity-60 disabled:grayscale">
                    {saving ? '保存中…' : nextValue === null ? '地形に戻す（NULL）' : nextValue ? '入村可にする（1）' : '入村不可にする（0）'}
                </button>
                <p id="village-change-status" aria-live="polite" className="mt-2 text-center text-xs">
                    {error || disableReason || message || '選択するとすぐに保存されます。'}
                </p>
            </section>}
        </div>
    );
}
