import {useEffect, useRef, useState} from 'react';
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
};

type Props = {
    prefectures: { id: number; name: string }[];
    terrains: { code: string; name: string }[];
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
                const hexIndex = latLngToCell(lat, lng, H3_RESOLUTION);
                // 登録済みセルも選択できるので、地形の更新と削除に同じ選択操作を使える。
                setSelectedHexes(previous => {
                    const next = new Set(previous);
                    if (next.has(hexIndex)) next.delete(hexIndex);
                    else next.add(hexIndex);
                    return next;
                });
            });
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
        updateHexSource('selected-hex', selectedHexes);
    }, [selectedHexes]);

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
                geometry: {type: 'Polygon' as const, coordinates: [boundary]},
            };
        });
        source.setData({type: 'FeatureCollection', features});
    };


    // DB保存処理
    // 保存処理
    const handleSave = async (mode: 'save' | 'delete') => {
        if (!loaded || saving || selectedHexes.size === 0) return;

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
                    // 表示したい文字（村名があれば村名、なければ地形名など）
                    label: village.name || village.terrain_name || village.terrain_code,
                    color: village.terrain_color,
                },
                geometry: {type: 'Polygon' as const, coordinates: [boundary]},
            };
        });
        source.setData({type: 'FeatureCollection', features});
    };

    return (
        <div className="relative w-screen h-screen">
            <div ref={mapContainer} className="w-full h-full"/>
            <div className="absolute top-4 left-4 flex flex-col space-y-3 z-10">
                <a href="/settings"
                      className="w-fit px-4 py-2 bg-white text-gray-700 text-sm font-semibold rounded shadow">
                    ← 設定に戻る
                </a>
                <div className="bg-white/90 p-4 rounded-lg shadow-lg border border-gray-100">
                    <h1 className="font-bold text-gray-800 mb-2">村の登録・削除</h1>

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
                        onChange={e => setTerrainCode(e.target.value)}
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
                                disabled={!loaded || saving || selectedHexes.size === 0 || !prefId || !terrainCode}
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
                    {error && <p role="alert" className="mt-2 max-w-xs text-sm text-rose-700">{error}</p>}

                </div>
            </div>
        </div>
    );
}
