import { useEffect, useEffectEvent, useMemo, useRef, useState } from 'react';
import type { RefObject } from 'react';
import * as maplibregl from 'maplibre-gl';
import workerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?worker&url';
maplibregl.setWorkerUrl(workerUrl);
import type { Trip } from '../components/expeditions/types';
import { isValidCell, latLngToCell } from 'h3-js';
import { projectedCellWidth, selectVillageOnMap, recruitmentMarkerPosition, villageMenuAtDestination, type MapMenuAnchor } from '../map/villageMenuLayout';
import { playSoundEffect } from '@/audio/soundEffects';
import { useCharacters, useUser } from '@/stores/useInitialDataStore';
import { useWorldMapController } from '@/pages/world/context/WorldMapContext';
import { useWorldStore } from '@/pages/world/stores/useWorldStore';
import { useWorldUIStore } from '@/pages/world/stores/useWorldUIStore';
import {
    H3_RESOLUTION, MAP_BEARING, MAP_MAX_ZOOM,
    MAP_MIN_ZOOM, MAP_PITCH, MAP_STYLE_URL, MAP_ZOOM,
} from '@/pages/world/map/config';
import { addH3Layers, updateSelectedGrid, updateVisibleGrid } from '@/pages/world/map/h3Grid';
import { addRegisteredHexLayers, attachRegisteredHexLayer, drawVillageCells, DESTINATION_LAYER, RAISED_LAYER } from '@/pages/world/map/registeredHexLayer';
import { addWorldVillageAreas, drawWorldVillageAreas, highlightVillage, villageArea, villageChoice } from '../map/villageSelection';
import { travelRouteCamera } from '../map/travelRouteCamera';
import { routePosition } from '../map/characterTravelTrack';
import { villageHeight } from '../map/spiritTreeGrowth';
import { villageProjector } from '../map/villageSurface';
import type {DestinationMode} from './useFairyDestinations';
import type { RegisteredHex } from '@/pages/world/map/registeredHexLayer';
import { attachVillageHighlights } from '@/pages/world/map/villageHighlightLayer';
import { attachVillageFlags } from '../map/villageFlags';
import type { createWorldModelLayer } from '@/pages/world/map/worldModelLayer';
import { showTravelRoute } from '../map/travelRoutePreview';
import { mapCharacters } from '../map/mapCharacters';
import {attachBossPins, type BossMarker} from '../map/bossPins';
import {useBossBoard} from '../components/bosses/state';
import type { SpiritTree } from '@/pages/world/map/spiritTreeModels';

export type WorldMapInteractions = {
    destinationMode?: DestinationMode;
    destinations?: Set<string>;
    onDestination: (hex: string) => void;
    trips: Trip[];
    clockOffset: number;
    mapFairy: number | null;
    onMapFairy: (id: number | null) => void;
    onRecruit: (hex: string) => void;
    cellSelectionLocked: boolean;
    onMenu: (anchor: MapMenuAnchor | null) => void;
    onVillagePick?: (hex: string, kind: 'join' | 'found') => void;
    villageCandidate?: string | null;
};

// 入村前後で古い地図の色や操作対象を引き継がない。
const emptyCells: RegisteredHex[] = [];
const emptyCharacters: ReturnType<typeof useCharacters> = [];
type Viewport = { cells: RegisteredHex[]; selecting: boolean };

/** MapLibre初期化・H3描画・クリック操作・後片付けをひとまとめに。 */
export function useWorldMap(container: RefObject<HTMLDivElement | null>, { onMenu, onVillagePick, villageCandidate, cellSelectionLocked, trips, clockOffset, onRecruit, mapFairy, onMapFairy, destinationMode, destinations, onDestination }: WorldMapInteractions) {
    const mapRef = useRef<maplibregl.Map | null>(null);
    const modelLayer = useRef<ReturnType<typeof createWorldModelLayer> | null>(null);
    // 地図ごとに1つだけ保持し、先に読み込まれた開催情報も3Dレイヤーに渡す。
    const bossMarkers = useRef(new Map<number, BossMarker>());
    const offset = useRef(clockOffset);
    useEffect(() => { offset.current = clockOffset; }, [clockOffset]);
    useEffect(() => { if (cellSelectionLocked) modelLayer.current?.closeFairyInfo(); }, [cellSelectionLocked]);
    const selecting = !!onVillagePick;
    const confirming = selecting && !!villageCandidate;
    const [viewport, setViewport] = useState<Viewport | null>(null);
    const [failed, setFailed] = useState(false);
    const [retry, setRetry] = useState(0);
    const registered = viewport?.selecting === selecting ? viewport.cells : emptyCells;
    const updateVillageHighlights = useRef<ReturnType<typeof attachVillageHighlights> | null>(null);
    const { registerMap, homeCenter, ready } = useWorldMapController();
    const player = useUser();
    const home = player?.village;
    const journey = player?.village_journey;
    const homeHex: string | null = home?.hex_id ?? null;
    const homeLevel: number | undefined = home?.level;
    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map || confirming) return;
        // 確認画面を閉じたときも範囲を再取得し、同時開村で埋まったマスを更新する。
        // 入村後は selection を付けず、地形と精霊樹を通常の一覧に切り替える。
        // 開村を伴う移籍でも、地図を動かさずに新しい領域と精霊樹を取得する。
        return attachRegisteredHexLayer(map, cells => {
            setViewport({ cells, selecting });
            setFailed(false);
        }, () => setFailed(true), selecting);
    }, [ready, selecting, confirming, retry, homeHex]);

    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map || !selecting || !villageCandidate) return;
        const area = villageArea(registered, villageCandidate);
        if (!area) return;
        const clear = highlightVillage(map, area);
        const original = { center: map.getCenter(), zoom: map.getZoom() };
        const points = area.outline.flat(2).map(point => maplibregl.MercatorCoordinate.fromLngLat(point));
        // 確認パネルはPCで右側、スマホで下側。傾けた視点でも外周全体が空き領域に収まるようにする。
        function fitVillage() {
            if (!map) return;
            const { clientWidth: w, clientHeight: h } = map.getContainer();
            const right = w >= 768 ? w - Math.min(400, w * 0.43) : w;
            const bottom = w >= 768 ? h : h * 0.46;
            const gap = Math.min(36, right / 6, bottom / 6);
            if (!gap) return;
            const camera = travelRouteCamera(map, points, {
                left: gap, top: gap, right: right - gap, bottom: bottom - gap,
            }, Math.max(MAP_ZOOM, original.zoom));
            if (camera) map.easeTo({ ...camera, duration: 320 });
        }
        fitVillage();
        map.on('resize', fitVillage);
        return () => {
            if (mapRef.current !== map) return;
            map.off('resize', fitVillage);
            clear();
            map.jumpTo(original);
        };
    }, [ready, selecting, villageCandidate, registered]);
    // 所属村のレベルは既存の経験値通知で初期データが更新される。
    // 地形・モデル・旗のすべてに同じ段階の高さを渡す。精霊樹がないマスは平面のまま。
    const { spiritTrees, heights } = useMemo(() => {
        const spiritTrees: SpiritTree[] = [];
        const heights = new Map<string, number>();
        for (const { hex_id: hexId, is_developable, level } of registered) {
            if (is_developable !== true || typeof level !== 'number') continue;
            const current = hexId === homeHex ? homeLevel ?? level : level;
            // 初回の選択時は範囲とクリック位置をそろえるために全マスを平面にする。
            const height = selecting ? 0 : villageHeight(current);
            spiritTrees.push({ hexId, level: current, height });
            if (height > 0) heights.set(hexId, height);
        }
        return { spiritTrees, heights };
    }, [registered, homeHex, homeLevel, selecting]);
    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map) return;
        void drawVillageCells(map, registered, heights, selecting)?.catch(error => {
            if (mapRef.current === map) console.error('[WorldMap] 登録済みマスの描画に失敗', error);
        });
    }, [ready, registered, heights, selecting]);
    // 入村先の選択には専用の候補色がある。通常の外周は範囲が変わったときだけ作り直す。
    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map) return;
        void drawWorldVillageAreas(map, selecting ? emptyCells : registered)?.catch(error => {
            if (mapRef.current === map) console.error('[WorldMap] 村の範囲の描画に失敗', error);
        });
    }, [ready, registered, selecting]);
    const ownedCharacters = useCharacters();
    // 旧村の初期化後は再入村まで妖精に旧セルの参照が残る。候補地図には妖精も駐屯地の光も出さない。
    const characters = selecting ? emptyCharacters : ownedCharacters;
    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map?.getLayer(DESTINATION_LAYER)) return;
        const visible = destinations ? registered.filter(v => destinations.has(v.hex_id)).map(v => v.hex_id) : [];
        map.setPaintProperty(DESTINATION_LAYER, 'fill-color', destinationMode === 'station' ? '#548fd1' : '#ef767c');
        map.setFilter(DESTINATION_LAYER, visible.length ? ['in', ['get', 'hex_id'], ['literal', visible]] : ['==', ['get', 'hex_id'], '']);
    }, [ready, destinations, destinationMode, registered]);
    const recruit = useEffectEvent((hex:string)=>onRecruit(hex));
    const recruitingHexes = [...new Set(trips.filter(t=>t.recruiting).map(t=>t.target))].sort().join(',');
    useEffect(()=>{
        const map=mapRef.current;
        if (!ready || !map || !recruitingHexes || destinationMode || selecting) return;
        const markers=recruitingHexes.split(',').filter(isValidCell).map(hex=>{
            const button=document.createElement('button');
            button.type='button'; button.className='exp-recruit-marker'; button.textContent='⚑';
            button.title='合同収穫の募集を見る'; button.setAttribute('aria-label',button.title);
            button.onclick=e=>{e.stopPropagation();recruit(hex);};
            const point = recruitmentMarkerPosition(hex);
            const marker = new maplibregl.Marker({element:button}).setLngLat(point).addTo(map);
            return {marker, point, height: heights.get(hex) ?? 0};
        });
        // 合同収穫の旗も、回転・ズーム中に同じ村の上面へ追従させる。
        const raised = markers.filter(m => m.height > 0);
        function alignMarkers() {
            if (!map) return;
            const project = villageProjector(map);
            for (const {marker, point, height} of raised) {
                const base = map.project(point), top = project(point, height);
                marker.setOffset([top.x - base.x, top.y - base.y]);
            }
        }
        if (raised.length) {
            alignMarkers();
            map.on('move', alignMarkers);
        }
        return () => {
            map.off('move', alignMarkers);
            markers.forEach(({marker}) => marker.remove());
        };
    },[ready,recruitingHexes,destinationMode,heights,selecting]);
    // 討伐中の妖精を元の駐屯地に重ねて表示しない。
    const deployed=useBossBoard(s=>s.active);
    const userId=useUser()?.id;
    useEffect(()=>{
        if(ready && userId && homeHex && mapRef.current && !destinationMode)return attachBossPins(mapRef.current,bossMarkers.current);
    },[ready,userId,homeHex,destinationMode]);
    const stationed = useMemo(() => mapCharacters(characters, trips, deployed, journey, player?.name),
        [characters, trips, deployed, journey, player?.name]);
    const expedition = trips.find(t => t.state !== 'done' && t.members.some(m => m.mine && m.id === mapFairy && !m.settled_at));
    const member = expedition?.members.find(m => m.id === mapFairy);
    const route = member?.route ?? (member?.host ? expedition?.route : null);
    // 討伐中も妖精タップと右下の経路ボタンで同じ吹き出しを開く。
    const raid = stationed.find(f => f.id === mapFairy && f.boss);
    const returning = raid ? raid.activity?.phase === 'bossReturning' : expedition?.state === 'returning';
    const leg = raid?.trip;
    const bossPath = leg?.reverseFrom !== undefined
        // 地形によって速さが変わるので、実際に歩いた地点までを帰路として表示する。
        ? leg.path.slice(0, Math.ceil(routePosition(leg.reverseFrom, leg.path.length - 1, leg.offsets)) + 1).reverse()
        : leg?.path ?? (raid ? [raid.hexId] : []);
    // 移籍も討伐と同じ地図操作で開閉し、到着時に線と吹き出しを片付ける。
    const transfer = stationed.find(f => f.id === mapFairy && f.activity?.phase === 'transferring');
    const path = transfer ? transfer.trip?.path.join(',') : raid ? bossPath.join(',') : (returning ? route?.back : route?.out)?.path.join(',');
    const visibleFairy = !selecting && !cellSelectionLocked && (expedition || raid || transfer) ? mapFairy : null;
    useEffect(() => {
        if (mapFairy !== null && visibleFairy === null) onMapFairy(null);
    }, [mapFairy, visibleFairy, onMapFairy]);
    useEffect(() => {
        if (visibleFairy === null) return;
        modelLayer.current?.showFairyInfo(visibleFairy);
        return () => modelLayer.current?.closeFairyInfo();
    }, [visibleFairy]);
    const showInitialPopup = useEffectEvent(() => {
        if (visibleFairy !== null) modelLayer.current?.showFairyInfo(visibleFairy);
    });
    useEffect(() => {
        const map = mapRef.current;
        if (map && ready && visibleFairy !== null && path) {
            return showTravelRoute(map, path.split(','), null, returning ? 'returning' : 'outbound');
        }
    }, [ready, visibleFairy, path, returning]);
    const crystalHexes = useMemo(() => registered.filter(cell => cell.has_village_items).map(cell => cell.hex_id), [registered]);
    useEffect(() => {
        const map = mapRef.current;
        if (ready && map) return attachVillageFlags(map, registered, heights);
    }, [ready, registered, heights]);
    const menuHeight = useEffectEvent((hex: string) => heights.get(hex) ?? 0);
    const centerRef = useRef(homeCenter);

    // 地図を作り直さず、クリック時点の最新の入村状態に従って振り分ける。
    const handleMapClick = useEffectEvent((event: maplibregl.MapMouseEvent, map: maplibregl.Map) => {
        // 移動先は小窓を閉じるまで固定する。ドラッグ・ホイール・ピンチはMapLibreに任せる。
        if (cellSelectionLocked || confirming) return;
        // 傾いた視点では上面の真下に別の村があるため、立体に当たればそちらを優先する。
        const clickedHex = () => {
            const hit = heights.size ? map.queryRenderedFeatures(event.point, {layers: [RAISED_LAYER]})[0] : undefined;
            return hit?.properties.hex_id ?? latLngToCell(event.lngLat.lat, event.lngLat.lng, H3_RESOLUTION);
        };
        if (destinationMode) {
            const hex = clickedHex();
            if (destinations?.has(hex) && registered.some(v => v.hex_id === hex)) onDestination(hex);
            return;
        }
        const hit = !onVillagePick ? modelLayer.current?.fairyAt(event.point) : undefined;
        if (hit?.fairy.activity && hit.fairy.activity.phase !== 'relocating') {
            onMenu(null);
            onMapFairy(mapFairy === hit.fairy.id ? null : hit.fairy.id);
            return;
        }
        if (mapFairy !== null) {
            modelLayer.current?.closeFairyInfo();
            onMapFairy(null);
        }
        if (hit && !hit.fairy.activity) {
            map.stop();
            modelLayer.current?.hopFairy(hit.fairy.id);
            modelLayer.current?.closeFairyInfo();
            useWorldUIStore.getState().closeWindow('hexInfo');
            const x = hit.x, y = (hit.top + hit.bottom) / 2;
            const screen = map.getContainer();
            // 右下の帰還ボタンまで円弧全体が画面に収まるようにする。
            const safeX = Math.max(24, Math.min(x, screen.clientWidth - 124));
            const dx = x - safeX;
            const safeY = Math.max(Math.min(screen.clientHeight / 2, 186), Math.min(y, screen.clientHeight - 106));
            const dy = y - safeY;
            const location = map.unproject([x, y]);
            if (dx || dy) map.panBy([dx, dy], { duration: 0 });
            const center = map.project(location);
            onMenu({kind: 'fairy', fairyId: hit.fairy.id, name: hit.fairy.name, x: center.x, y: center.y,
                feetOffset: hit.bottom - y, cellWidth: projectedCellWidth(map, hit.fairy.hexId, location.lng)});
            return;
        }
        if (!onVillagePick && modelLayer.current?.inspectFairies(event.point)) {
            onMenu(null);
            return;
        }
        const clickLongitude = event.lngLat.lng;
        const clicked = clickedHex();
        const cell = registered.find(village => village.hex_id === clicked);
        // 既存村の周囲からも中心へ案内する。地形色だけの土地と範囲外のタップでは音も鳴らさない。
        const choice = onVillagePick && cell ? villageChoice(cell) : null;
        const hex = onVillagePick ? choice?.center : clicked;
        if (!hex) return;
        void playSoundEffect('click-2');
        // 入村候補の選択と通常の村選択で共通。クリック・タップしたセルの精霊樹を成長段階に応じて動かす。
        modelLayer.current?.pulseTree(hex);
        if (onVillagePick) {
            // 候補取得後に開村されたとき、緑の光を選んだ人に別の入村先を提示しない。
            if (choice?.kind) onVillagePick(hex, choice.kind);
            return;
        }
        if (!cell) onMenu(null);
        selectVillageOnMap(map, hex, clickLongitude, cell ? cell.can_station === true : null);
    });

    // 初回はこの座標で地図を生成し、入村確定時は表示中の地図の中心だけを更新する。
    // MapLibreは下余白の半分だけ中心を上にずらす。四隅の操作部は地図に重ね、固定の下余白を設けない。
    // 所属村を基準にし、パネル操作では更新しない。
    useEffect(() => {
        centerRef.current = homeCenter;
        mapRef.current?.setCenter(homeCenter);
    }, [homeCenter]);

    useEffect(() => {
        if (!container.current || mapRef.current) return;

        const map = new maplibregl.Map({
            container: container.current,
            style: MAP_STYLE_URL,
            center: centerRef.current,
            zoom: MAP_ZOOM,
            pitch: MAP_PITCH,
            bearing: MAP_BEARING,
            doubleClickZoom: false,
            minZoom: MAP_MIN_ZOOM,
            maxZoom: MAP_MAX_ZOOM,
            dragRotate: true,
            pitchWithRotate: false,
            touchPitch: false, // スマホの2本指で角度変更を禁止する
        });
        mapRef.current = map;
        let unsubscribeSelection: (() => void) | undefined;
        let cancelReveal: (() => void) | undefined;

        const onMoveEnd = (event: maplibregl.MapMovementEvent & { villageMenuHex?: string; canStation?: boolean }) => {
            updateVisibleGrid(map);
            const hex = event.villageMenuHex;
            if (hex && hex === useWorldStore.getState().activeHex) {
                onMenu(villageMenuAtDestination(map, hex, event.canStation === true, menuHeight(hex)));
            }
        };
        const closeMenu = () => onMenu(null);
        const onMapClick = (e: maplibregl.MapMouseEvent) => {
            handleMapClick(e, map);
        };
        const onLoad = () => {
            addH3Layers(map);
            // H3選択マスの下に、表示範囲に含まれる登録済みマスを描画する。
            addRegisteredHexLayers(map);
            // 村の色よりも目的地・所属村・駐屯地の目印を優先する。
            addWorldVillageAreas(map, DESTINATION_LAYER);
            updateVillageHighlights.current = attachVillageHighlights(map);
            updateVisibleGrid(map);
            const select = ({ activeHex }: { activeHex: string | null }) => {
                cancelReveal?.();
                cancelReveal = updateSelectedGrid(map, activeHex);
            };
            select(useWorldStore.getState());
            unsubscribeSelection = useWorldStore.subscribe(select);
            map.on('moveend', onMoveEnd);
            map.on('movestart', closeMenu);
            map.on('resize', closeMenu);
            map.on('click', onMapClick);
            registerMap(map);
        };

        map.on('load', onLoad);
        return () => {
            // 画面離脱時にAPI取得を中断する処理は表示範囲を購読するeffectが担当する。
            unsubscribeSelection?.();
            cancelReveal?.();
            updateVillageHighlights.current?.dispose();
            map.off('load', onLoad);
            map.off('moveend', onMoveEnd);
            map.off('movestart', closeMenu);
            map.off('resize', closeMenu);
            map.off('click', onMapClick);
            registerMap(null);
            map.remove();  // 再表示時の二重初期化やWebGLリソース漏れを防ぐ。
            modelLayer.current = null;
            updateVillageHighlights.current = null;
            mapRef.current = null;
        };
    }, [container, registerMap, onMenu]);

    useEffect(() => {
        // レイヤー作成後と入村確定時に強調するセルを切り替える。
        if (ready) updateVillageHighlights.current?.update(homeHex,
            characters.flatMap(character => character.stay_village?.hex_id ? [character.stay_village.hex_id] : []),
            characters.flatMap(character => character.destination_village ? [character.destination_village.hex_id] : []));
    }, [ready, homeHex, characters]);

    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map) return;

        if (modelLayer.current) {
            modelLayer.current.setHomeVillage(homeHex);
            modelLayer.current.setCharacters(stationed);
            modelLayer.current.setTrees(spiritTrees, heights);
            modelLayer.current.setCrystalHexes(crystalHexes);
            return;
        }
        if (!homeHex && !stationed.length && !spiritTrees.length && !crystalHexes.length) return;

        // 3D表示対象があるときだけ読み込む。離脱時やデータ更新後の古い読み込み結果は破棄する。
        let cancelled = false;
        void import('@/pages/world/map/worldModelLayer').then(({ createWorldModelLayer }) => {
            if (cancelled || mapRef.current !== map) return;
            const layer = createWorldModelLayer(map, { clock: () => Date.now() + offset.current, bossMarkers: bossMarkers.current });
            map.addLayer(layer);
            modelLayer.current = layer;
            layer.setHomeVillage(homeHex);
            layer.setCharacters(stationed);
            showInitialPopup();
            layer.setTrees(spiritTrees, heights);
            layer.setCrystalHexes(crystalHexes);
        }).catch((error) => {
            if (!cancelled) console.error('[WorldMap] 3Dレイヤーを追加できませんでした', error);
        });
        return () => { cancelled = true; };
    }, [ready, homeHex, stationed, spiritTrees, heights, crystalHexes]);

    return {
        failed,
        loading: viewport?.selecting !== selecting,
        empty: !registered.length,
        retry: () => { setFailed(false); setRetry(count => count + 1); },
    };
}
