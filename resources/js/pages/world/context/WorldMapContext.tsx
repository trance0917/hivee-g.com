import { createContext, useCallback, useContext, useMemo, useRef, useState } from 'react';
import type { PropsWithChildren } from 'react';
import type { Map } from 'maplibre-gl';

import { MAP_BEARING, MAP_CENTER, MAP_PITCH, MAP_ZOOM } from '@/pages/world/map/config';
import { useUser } from '@/stores/useInitialDataStore';
import { showTravelRoute } from '../map/travelRoutePreview';
import { startGpsView, type GpsOverlay } from '../map/gpsHarvestView';
import { selectVillageOnMap } from '../map/villageMenuLayout';
import { cellToLatLng } from 'h3-js';
import { routePosition } from '../map/characterTravelTrack';
import type { VillageJourney } from '../map/mapCharacters';

// 所属はすでに新村でも、移籍中の初期位置とホームボタンは歩いている本人の位置に合わせる。
function journeyCenter(trip: VillageJourney): [number, number] {
    const progress = Math.max(0, Math.min(1, (Date.now() / 1000 - trip.start) / (trip.end - trip.start)));
    const position = routePosition(progress, trip.path.length - 1, trip.offsets ?? undefined);
    const i = Math.min(trip.path.length - 2, Math.floor(position));
    const [y, x] = cellToLatLng(trip.path[i]), [toY, toX] = cellToLatLng(trip.path[i + 1]);
    return [x + (toX - x) * (position - i), y + (toY - y) * (position - i)];
}

/** 複数パネルから操作するための共通インターフェース。マップ本体はZustandには入れない。 */
type MapController = {
    homeCenter: [number, number];
    ready: boolean;
    registerMap: (map: Map | null) => void;
    focusVillage: (center: [number, number]) => void;
    visitVillage: (hex: string, canStation: boolean) => void;
    resetView: () => void;
    startGps: (overlay: GpsOverlay) => ReturnType<typeof startGpsView> | undefined;
    previewTravelRoute: (path: string[], dialog: HTMLDialogElement) => (() => void) | undefined;
};

const Context = createContext<MapController | null>(null);

export function WorldMapProvider({ children, onVisitVillage }: PropsWithChildren<{onVisitVillage: () => void}>) {
    const mapRef = useRef<Map | null>(null);
    const [ready, setReady] = useState(false);
    const player = useUser();
    const village = player?.village;
    const trip: VillageJourney | null = player?.village_journey;
    const lng: number = village?.longitude ?? MAP_CENTER.lng;
    const lat: number = village?.latitude ?? MAP_CENTER.lat;
    // MapLibreは経度・緯度の順。初期データを再取得しても同じ座標なら視点を維持する。
    const homeCenter = useMemo<[number, number]>(() => trip ? journeyCenter(trip) : [lng, lat], [lng, lat, trip?.start, trip?.end]);

    const registerMap = useCallback((map: Map | null) => {
        mapRef.current = map;
        setReady(map !== null);
    }, []);
    const focusVillage = useCallback((center: [number, number]) => {
        mapRef.current?.flyTo({
            center,
            zoom: MAP_ZOOM,
            pitch: MAP_PITCH,
            bearing: MAP_BEARING,
            duration: 800,
        });
    }, []);
    const resetView = useCallback(() => focusVillage(trip ? journeyCenter(trip) : homeCenter), [focusVillage, homeCenter, trip]);
    const visitVillage = useCallback((hex: string, canStation: boolean) => {
        const map = mapRef.current;
        if (!map) return;
        onVisitVillage();
        selectVillageOnMap(map, hex, map.getCenter().lng, canStation, {
            zoom: MAP_ZOOM, pitch: MAP_PITCH, bearing: MAP_BEARING, duration: 800,
        });
    }, [onVisitVillage]);
    const previewTravelRoute = useCallback((path: string[], dialog: HTMLDialogElement) => {
        if (mapRef.current) return showTravelRoute(mapRef.current, path, dialog);
    }, []);

    // GPSの座標は共通ストアやURLに残さず、収穫画面が開いている間だけ地図に投影する。
    const startGps = useCallback((overlay: GpsOverlay) => {
        if (mapRef.current) return startGpsView(mapRef.current, overlay);
    }, []);
    const value = useMemo(
        () => ({ ready, registerMap, focusVillage, visitVillage, resetView, homeCenter, previewTravelRoute, startGps }),
        [ready, registerMap, focusVillage, visitVillage, resetView, homeCenter, previewTravelRoute, startGps],
    );

    return <Context.Provider value={value}>{children}</Context.Provider>;
}

export function useWorldMapController(): MapController {
    const context = useContext(Context);
    if (!context) throw new Error('WorldMapProvider の中で呼び出してね');
    return context;
}
