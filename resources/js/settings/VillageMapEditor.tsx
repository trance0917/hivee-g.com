import {useEffect, useEffectEvent, useRef, useState} from 'react';
import * as maplibregl from 'maplibre-gl';
import 'maplibre-gl/dist/maplibre-gl.css';
import workerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?worker&url';
import {latLngToCell, cellToBoundary, gridDisk, cellToLatLng, polygonToCells} from 'h3-js';
import { MAP_STYLE_URL } from '@/pages/world/map/config';
import TerrainEligibilityDialog, {type TerrainDefaults} from './TerrainEligibilityDialog';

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
    // 周囲6マスの可否は、精霊樹を置けるかどうかと別の設定。
    is_territory_eligible: boolean;
    terrain_is_territory_eligible: boolean;
    is_territory_eligible_override: boolean | null;
    territory_role: 'center' | 'surrounding' | null;
};

type Props = {
    prefectures: { id: number; name: string }[];
    terrains: TerrainDefaults[];
};

const eligibilityLabels = {is_developable: '中心拠点', is_territory_eligible: '周囲6マス'} as const;
type Eligibility = keyof typeof eligibilityLabels;

export default function VillageMapEditor({ prefectures, terrains: initialTerrains }: Props) {
    const mapContainer = useRef<HTMLDivElement>(null);
    const mapRef = useRef<maplibregl.Map | null>(null);

    const [selectedHexes, setSelectedHexes] = useState<Set<string>>(new Set());
    // ★ hex_id をキーにした Map で管理すると扱いやすい
    const [registeredVillages, setRegisteredVillages] = useState<Map<string, RegisteredVillage>>(new Map());
    const [terrains, setTerrains] = useState(initialTerrains);
    const [editingDefaults, setEditingDefaults] = useState(false);

    const [prefId, setPrefId] = useState(prefectures.find(p => p.id === 27)?.id ?? prefectures[0]?.id);
    const [terrainCode, setTerrainCode] = useState(terrains.find(t => t.code === 'plain')?.code ?? terrains[0]?.code);
    const [loaded, setLoaded] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const [bulk, setBulk] = useState(false);
    const [menu, setMenu] = useState<{hex: string; x: number; y: number} | null>(null);
    const village = menu ? registeredVillages.get(menu.hex) : undefined;
    // 個別設定と地形設定で同じ固定制限を表示する。ドロップ設定は利用できる。
    const settlementLocked = village && terrains.find(t => t.code === village.terrain_code)?.settlement_locked;
    // 継承中は地形と逆の値だけ、上書き中は地形に戻す操作だけを提示する。
    function toggleValue(cell: RegisteredVillage, field: Eligibility) {
        return cell[`${field}_override`] === null ? !cell[field] : null;
    }
    // 村の上書き解除で入村可のままになる場合や、入村可に戻す操作は妨げない。
    function conflict(cell: RegisteredVillage, field: Eligibility, value: boolean | null) {
        if (value ?? cell[`terrain_${field}`]) return null;
        if (field === 'is_developable') return cell.is_developable ? cell.disable_reason : null;
        return cell.territory_role === 'surrounding' ? '開村済みの村の周囲6マスを不可に変更できません。' : null;
    }
    // 地形の一括変更では、村独自の上書きは維持される。対象外のマスを選択解除できるように示す。
    const terrain = terrains.find(t => t.code === terrainCode);
    const selectedCells = bulk ? [...selectedHexes].map(hex => registeredVillages.get(hex)).filter(cell => cell !== undefined) : [];
    const deleteConflict = selectedCells.find(cell => cell.territory_role || cell.disable_reason);
    let bulkConflict: string | null = null;
    if (terrain) {
        for (const cell of selectedCells) {
            // 固定地形への変更では元の「可」が解除される。中心・周囲・駐屯中のマスを事前に案内する。
            const reason = terrain.settlement_locked
                ? cell.disable_reason ?? conflict(cell, 'is_territory_eligible', false)
                : conflict(cell, 'is_developable', cell.is_developable_override ?? terrain.is_developable ?? false)
                    ?? conflict(cell, 'is_territory_eligible', cell.is_territory_eligible_override ?? terrain.is_territory_eligible);
            if (reason) {
                bulkConflict = `${cell.name || cell.terrain_name}（${cell.hex_id}）${reason}`;
                break;
            }
        }
    }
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
    const saveDevelopability = async (target: RegisteredVillage, field: Eligibility) => {
        const value = toggleValue(target, field);
        if (saving || conflict(target, field, value)) return;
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
                body: JSON.stringify({[field]: value === null ? null : Number(value)}),
            });
            if (!response.ok) {
                // 一覧取得後に入村・駐屯が発生した場合は、サーバーが拒否した理由を表示する。
                const body = response.status === 409 ? await response.json().catch(() => null) : null;
                throw new Error(body?.message ?? (response.status === 404
                    ? '村または地形が見つかりません。再読み込みしてください。' : 'マスの設定を保存できませんでした。'));
            }
            const result: RegisteredVillage = await response.json();
            setRegisteredVillages(previous => new Map(previous).set(target.hex_id, {...target, ...result}));
            setMessage(`${eligibilityLabels[field]}の設定を保存しました。`);
        } catch (error) {
            setError(error instanceof Error ? error.message : 'マスの設定を保存できませんでした。');
        } finally {
            setSaving(false);
        }
    };

    // 地形の既定値を編集したら、各マスに保存済みの個別指定を保ちながら実効値を反映する。
    function applyTerrainDefault(updated: TerrainDefaults) {
        setTerrains(previous => previous.map(t => t.code === updated.code ? updated : t));
        setRegisteredVillages(previous => {
            const next = new Map(previous);
            for (const [hex, cell] of previous) {
                if (cell.terrain_code === updated.code) {
                    next.set(hex, {...cell, terrain_is_territory_eligible: updated.is_territory_eligible,
                        is_territory_eligible: cell.is_territory_eligible_override ?? updated.is_territory_eligible});
                }
            }
            return next;
        });
    }

    // DB保存処理
    // 保存処理
    const handleSave = async (mode: 'save' | 'delete') => {
        if (!loaded || saving || selectedHexes.size === 0) return;
        if (mode === 'save' && bulkConflict) return;
        if (mode === 'delete' && deleteConflict) return;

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
                        + (village.is_developable_override === null ? '' : village.is_developable ? '［中心可］' : '［中心不可］')
                        + (village.is_territory_eligible_override === null ? '' : village.is_territory_eligible ? '［周囲可］' : '［周囲不可］'),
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
                        {['マス設定', '登録・削除'].map((label, i) => (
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
                    {!bulk && <button type="button" className="mt-2 cursor-pointer text-sm underline underline-offset-4"
                        disabled={!loaded || saving} onClick={() => { setMenu(null); setEditingDefaults(true); }}>
                        地形ごとの周囲設定
                    </button>}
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
                                disabled={!loaded || saving || !selectedCells.length || !!deleteConflict}
                            >削除
                            </button>
                        </li>
                    </ul>
                    {terrain?.settlement_locked && <p className="mt-2 max-w-56 text-sm text-stone-700">
                        個別設定は解除され、通行可・中心不可・周囲不可になります。
                    </p>}
                    {bulkConflict && <p role="status" className="mt-2 max-w-56 text-sm text-rose-800">
                        {bulkConflict} このマスの選択を解除するか、地形を変更してください。
                    </p>}
                    {deleteConflict && <p className="mt-2 max-w-56 text-sm text-stone-700">
                        {deleteConflict.hex_id} は村で使用中のため削除できません。
                    </p>}
                    </div>
                    {error && <p role="alert" className="mt-2 max-w-xs text-sm text-rose-700">{error}</p>}

                </div>
            </div>
            {/* 画面端でも操作が収まるようにし、地図を動かしたらメニューを閉じる。 */}
            {editingDefaults && <TerrainEligibilityDialog terrains={terrains} onSave={applyTerrainDefault}
                onClose={() => setEditingDefaults(false)} />}
            {menu && village && <section aria-label="選択したマスの開村設定"
                className="absolute z-20 w-[min(20rem,95vw)] max-h-[min(95dvh,28rem)] overflow-auto rounded-md border border-[#d8b77e] bg-[#fffaf0] p-4 text-[#513c2c] shadow-xl"
                style={{left: `clamp(2.5vw, calc(${menu.x}px - 10rem), 97.5vw - 20rem)`,
                    top: `clamp(2.5dvh, ${menu.y + 12}px, 97.5dvh - 28rem)`}}>
                <button type="button" aria-label="閉じる" className="absolute top-0 right-0 size-11 cursor-pointer text-xl"
                    onClick={() => setMenu(null)}>×</button>
                <h2 className="wrap-anywhere pr-7 font-bold">{village.name ? `${village.name}（${village.terrain_name}）` : village.terrain_name}</h2>
                <div className="mt-1 flex items-center justify-between text-xs">
                    <span className="text-stone-500">{village.hex_id}</span>
                    <span>{village.territory_role === 'center' ? '開村済み・中心' : village.territory_role ? '開村済み・周囲' : '未開村'}</span>
                </div>
                {settlementLocked ? <p className="mt-3 border-t border-[#ead6b0] pt-3 text-sm">
                    中心拠点・周囲6マスともに不可（固定）です。通行・収穫はできます。
                </p> : (['is_developable', 'is_territory_eligible'] as const).map(field => {
                    const value = toggleValue(village, field);
                    const reason = conflict(village, field, value);
                    const base = village[`terrain_${field}`];
                    const action = value === null ? '地形に戻す' : value ? '可にする' : '不可にする';
                    return <div key={field} className="mt-3 border-t border-[#ead6b0] pt-3">
                        <div className="flex items-center justify-between gap-2 text-sm">
                            <div>
                                <strong>{eligibilityLabels[field]}</strong>
                                <span className={village[field] ? 'ml-2 text-emerald-800' : 'ml-2 text-rose-800'}>{village[field] ? '可' : '不可'}</span>
                                <p className="mt-1 text-xs text-stone-600">
                                    地形 {base === null ? '未設定' : base ? '可' : '不可'} ／ {value === null ? '個別指定' : '地形を継承'}
                                </p>
                            </div>
                            <button type="button" disabled={saving || !!reason} aria-label={`${eligibilityLabels[field]}を${action}`}
                                onClick={() => saveDevelopability(village, field)}
                                className="min-h-11 shrink-0 cursor-pointer rounded border border-[#c9a56a] bg-[#6b513b] px-3 py-2 text-white enabled:hover:bg-[#806349] disabled:cursor-not-allowed disabled:opacity-60">
                                {action}
                            </button>
                        </div>
                        {reason && <p className="mt-1 text-xs text-rose-800">{reason}</p>}
                    </div>;
                })}
                {!settlementLocked && <p id="village-change-status" aria-live="polite" className="mt-2 text-center text-xs">
                    {saving ? '保存中…' : error || message || '選択するとすぐに保存されます。'}
                </p>}
                {/* 未命名の村も現在のマスから直接ドロップ設定を開ける。 */}
                <a className="mt-2 block text-center text-sm underline underline-offset-4"
                    href={`/settings/village-drops?hex=${encodeURIComponent(village.hex_id)}`}>村独自ドロップを設定</a>
            </section>}
        </div>
    );
}
