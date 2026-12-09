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
    H3_RESOLUTION, HOME_VILLAGE_OFFSET_Y_PX, MAP_BEARING, MAP_MAX_ZOOM,
    MAP_MIN_ZOOM, MAP_PITCH, MAP_STYLE_URL, MAP_ZOOM,
} from '@/pages/world/map/config';
import { addH3Layers, updateSelectedGrid, updateVisibleGrid } from '@/pages/world/map/h3Grid';
import { attachRegisteredHexLayer, DESTINATION_LAYER } from '@/pages/world/map/registeredHexLayer';
import type {DestinationMode} from './useFairyDestinations';
import type { RegisteredHex } from '@/pages/world/map/registeredHexLayer';
import { attachVillageHighlights } from '@/pages/world/map/villageHighlightLayer';
import type { createWorldModelLayer } from '@/pages/world/map/worldModelLayer';
import { showTravelRoute } from '../map/travelRoutePreview';
import { mapCharacters } from '../map/mapCharacters';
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
    onVillagePick?: (hex: string) => void;
};

/** MapLibre初期化・H3描画・クリック操作・後片付けをひとまとめに。 */
export function useWorldMap(container: RefObject<HTMLDivElement | null>, { onMenu, onVillagePick, cellSelectionLocked, trips, clockOffset, onRecruit, mapFairy, onMapFairy, destinationMode, destinations, onDestination }: WorldMapInteractions): void {
    const mapRef = useRef<maplibregl.Map | null>(null);
    const modelLayer = useRef<ReturnType<typeof createWorldModelLayer> | null>(null);
    const offset = useRef(clockOffset);
    useEffect(() => { offset.current = clockOffset; }, [clockOffset]);
    useEffect(() => { if (cellSelectionLocked) modelLayer.current?.closeFairyInfo(); }, [cellSelectionLocked]);
    const [registered, setRegistered] = useState<RegisteredHex[]>([]);
    const updateVillageHighlights = useRef<ReturnType<typeof attachVillageHighlights> | null>(null);
    const { registerMap, homeCenter, ready } = useWorldMapController();
    const home = useUser()?.village;
    const homeHex: string | null = home?.hex_id ?? null;
    const homeLevel: number | undefined = home?.level;
    const characters = useCharacters();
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
        if (!ready || !map || !recruitingHexes || destinationMode) return;
        const markers=recruitingHexes.split(',').filter(isValidCell).map(hex=>{
            const button=document.createElement('button');
            button.type='button'; button.className='exp-recruit-marker'; button.textContent='⚑';
            button.title='合同収穫の募集を見る'; button.setAttribute('aria-label',button.title);
            button.onclick=e=>{e.stopPropagation();recruit(hex);};
            return new maplibregl.Marker({element:button}).setLngLat(recruitmentMarkerPosition(hex)).addTo(map);
        });
        return ()=>markers.forEach(m=>m.remove());
    },[ready,recruitingHexes,destinationMode]);
    const stationed = useMemo(() => mapCharacters(characters, trips), [characters, trips]);
    const expedition = trips.find(t => t.state !== 'done' && t.members.some(m => m.mine && m.id === mapFairy && !m.settled_at));
    const member = expedition?.members.find(m => m.id === mapFairy);
    const route = member?.route ?? (member?.host ? expedition?.route : null);
    const returning = expedition?.state === 'returning';
    const path = (returning ? route?.back : route?.out)?.path.join(',');
    const visibleFairy = !cellSelectionLocked && expedition ? mapFairy : null;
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
    const spiritTrees = useMemo(() => {
        const trees: SpiritTree[] = [];
        for (const { hex_id: hexId, is_developable, level } of registered) {
            if (is_developable !== true || typeof level !== 'number') continue;
            // 所属村のレベルは既存の経験値通知で初期データが更新される。
            trees.push({ hexId, level: hexId === homeHex ? homeLevel ?? level : level });
        }
        return trees;
    }, [registered, homeHex, homeLevel]);
    const crystalHexes = useMemo(() => registered.filter(cell => cell.has_village_items).map(cell => cell.hex_id), [registered]);
    const centerRef = useRef(homeCenter);

    // 地図を作り直さず、クリック時点の最新の入村状態に従って振り分ける。
    const handleMapClick = useEffectEvent((event: maplibregl.MapMouseEvent, map: maplibregl.Map) => {
        // 移動先は小窓を閉じるまで固定する。ドラッグ・ホイール・ピンチはMapLibreに任せる。
        if (cellSelectionLocked) return;
        if (destinationMode) {
            const hex = latLngToCell(event.lngLat.lat, event.lngLat.lng, H3_RESOLUTION);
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
            modelLayer.current?.closeFairyInfo();
            useWorldUIStore.getState().closeWindow('hexInfo');
            const x = hit.x, y = (hit.top + hit.bottom) / 2;
            const screen = map.getContainer();
            // 真右のバッグまで円弧全体が画面に収まるようにする。
            const safeX = Math.max(24, Math.min(x, screen.clientWidth - 124));
            const dx = x - safeX;
            const dy = Math.min(0, y - Math.min(screen.clientHeight / 2, 186));
            const location = map.unproject([x, y]);
            if (dx || dy) map.panBy([dx, dy], { duration: 0 });
            const center = map.project(location);
            onMenu({kind: 'fairy', fairyId: hit.fairy.id, name: hit.fairy.name, x: center.x, y: center.y,
                cellWidth: projectedCellWidth(map, hit.fairy.hexId, location.lng)});
            return;
        }
        if (!onVillagePick && modelLayer.current?.inspectFairies(event.point)) {
            onMenu(null);
            return;
        }
        const clickLongitude = event.lngLat.lng;
        const hex = latLngToCell(event.lngLat.lat, clickLongitude, H3_RESOLUTION);
        void playSoundEffect('click-2');
        // 入村候補の選択と通常の村選択で共通。クリック・タップしたセルの精霊樹を成長段階に応じて動かす。
        modelLayer.current?.pulseTree(hex);
        if (onVillagePick) {
            onVillagePick(hex);
            return;
        }
        const cell = registered.find(village => village.hex_id === hex);
        if (!cell) onMenu(null);
        selectVillageOnMap(map, hex, clickLongitude, cell ? cell.is_developable === true : null);
    });

    // 初回はこの座標で地図を生成し、入村確定時は表示中の地図の中心だけを更新する。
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
        let cleanupRegisteredHexes: (() => void) | null = null;
        let unsubscribeSelection: (() => void) | undefined;
        let cancelReveal: (() => void) | undefined;

        const onMoveEnd = (event: maplibregl.MapMovementEvent & { villageMenuHex?: string; canStation?: boolean }) => {
            updateVisibleGrid(map);
            const hex = event.villageMenuHex;
            if (hex && hex === useWorldStore.getState().activeHex) {
                onMenu(villageMenuAtDestination(map, hex, event.canStation === true));
            }
        };
        const closeMenu = () => onMenu(null);
        const onMapClick = (e: maplibregl.MapMouseEvent) => {
            handleMapClick(e, map);
        };
        const onLoad = () => {
            addH3Layers(map);
            // H3選択マスの下に、表示範囲に含まれる登録済みマスを描画する。
            cleanupRegisteredHexes = attachRegisteredHexLayer(map, setRegistered);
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
            cleanupRegisteredHexes?.(); // 画面離脱時にAPI取得を中断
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
        // MapLibreは下余白の半分だけ中心を上にずらす。所属村を基準にし、パネル操作では更新しない。
        mapRef.current?.setPadding({ bottom: homeHex ? HOME_VILLAGE_OFFSET_Y_PX * 2 : 0 });
    }, [homeHex]);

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
            modelLayer.current.setTrees(spiritTrees);
            modelLayer.current.setCrystalHexes(crystalHexes);
            return;
        }
        if (!homeHex && !stationed.length && !spiritTrees.length && !crystalHexes.length) return;

        // 3D表示対象があるときだけ読み込む。離脱時やデータ更新後の古い読み込み結果は破棄する。
        let cancelled = false;
        void import('@/pages/world/map/worldModelLayer').then(({ createWorldModelLayer }) => {
            if (cancelled || mapRef.current !== map) return;
            const layer = createWorldModelLayer(map, { clock: () => Date.now() + offset.current });
            map.addLayer(layer);
            modelLayer.current = layer;
            layer.setHomeVillage(homeHex);
            layer.setCharacters(stationed);
            showInitialPopup();
            layer.setTrees(spiritTrees);
            layer.setCrystalHexes(crystalHexes);
        }).catch((error) => {
            if (!cancelled) console.error('[WorldMap] 3Dレイヤーを追加できませんでした', error);
        });
        return () => { cancelled = true; };
    }, [ready, homeHex, stationed, spiritTrees, crystalHexes]);

}
