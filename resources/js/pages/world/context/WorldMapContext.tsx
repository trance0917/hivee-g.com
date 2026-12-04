import { createContext, useCallback, useContext, useMemo, useRef, useState } from 'react';
import type { PropsWithChildren } from 'react';
import type { Map } from 'maplibre-gl';

import { MAP_BEARING, MAP_CENTER, MAP_PITCH, MAP_ZOOM } from '@/pages/world/map/config';
import { useUser } from '@/stores/useInitialDataStore';
import { showTravelRoute } from '../map/travelRoutePreview';

/** 複数パネルから操作するための共通インターフェース。マップ本体はZustandには入れない。 */
type MapController = {
    homeCenter: [number, number];
    ready: boolean;
    registerMap: (map: Map | null) => void;
    zoomIn: (around?: [number, number]) => void;
    zoomOut: (around?: [number, number]) => void;
    focusVillage: (center: [number, number]) => void;
    resetView: () => void;
    previewTravelRoute: (path: string[], dialog: HTMLDialogElement) => (() => void) | undefined;
};

const Context = createContext<MapController | null>(null);

export function WorldMapProvider({ children }: PropsWithChildren) {
    const mapRef = useRef<Map | null>(null);
    const [ready, setReady] = useState(false);
    const village = useUser()?.village;
    const lng: number = village?.longitude ?? MAP_CENTER.lng;
    const lat: number = village?.latitude ?? MAP_CENTER.lat;
    // MapLibreは経度・緯度の順。初期データを再取得しても同じ座標なら視点を維持する。
    const homeCenter = useMemo<[number, number]>(() => [lng, lat], [lng, lat]);

    const registerMap = useCallback((map: Map | null) => {
        mapRef.current = map;
        setReady(map !== null);
    }, []);
    const zoomBy = useCallback((step: number, around?: [number, number]) => {
        const map = mapRef.current;
        if (map) map.zoomTo(map.getZoom() + step, { duration: 300, around });
    }, []);
    const zoomIn = useCallback((around?: [number, number]) => zoomBy(1, around), [zoomBy]);
    const zoomOut = useCallback((around?: [number, number]) => zoomBy(-1, around), [zoomBy]);
    const focusVillage = useCallback((center: [number, number]) => {
        mapRef.current?.flyTo({
            center,
            zoom: MAP_ZOOM,
            pitch: MAP_PITCH,
            bearing: MAP_BEARING,
            duration: 800,
        });
    }, []);
    const resetView = useCallback(() => focusVillage(homeCenter), [focusVillage, homeCenter]);
    const previewTravelRoute = useCallback((path: string[], dialog: HTMLDialogElement) => {
        if (mapRef.current) return showTravelRoute(mapRef.current, path, dialog);
    }, []);

    const value = useMemo(
        () => ({ ready, registerMap, zoomIn, zoomOut, focusVillage, resetView, homeCenter, previewTravelRoute }),
        [ready, registerMap, zoomIn, zoomOut, focusVillage, resetView, homeCenter, previewTravelRoute],
    );

    return <Context.Provider value={value}>{children}</Context.Provider>;
}

export function useWorldMapController(): MapController {
    const context = useContext(Context);
    if (!context) throw new Error('WorldMapProvider の中で呼び出してね');
    return context;
}
