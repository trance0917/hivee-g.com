import axios from 'axios';
import { useCallback, useEffect, useRef, useState } from 'react';
import type { Trip } from './types';
import { VILLAGE_STOCK_CHANGED } from '../../villageStockEvents';
import { useInitialDataStore } from '@/stores/useInitialDataStore';

export function useExpeditions(userId?: number) {
    const [trips, setTrips] = useState<Trip[]>([]);
    const [error, setError] = useState('');
    const timer = useRef<number>(0);
    const active = useRef<AbortController | null>(null);
    const previous = useRef<Trip[]>([]);
    const offset = useRef(0);
    const refresh = useCallback(async () => {
        if (!userId) return;
        active.current?.abort();
        window.clearTimeout(timer.current);
        const request = new AbortController();
        active.current = request;
        let delay = 15000;
        try {
            const { data } = await axios.get<{ trips: Trip[]; now: string }>('/api/expeditions', { signal: request.signal, loadingScope: false });
            if (request.signal.aborted) return;
            const now = Date.parse(data.now);
            offset.current = now - Date.now();
            const deadlines = data.trips.flatMap(t => t.next_at ? [Date.parse(t.next_at) - now + 150] : []);
            delay = Math.max(300, Math.min(delay, ...deadlines));
            const changed = data.trips.some(t => (t.state === 'returning' || t.state === 'done')
                && !previous.current.some(p => p.id === t.id && p.state === t.state));
            if (JSON.stringify(previous.current) !== JSON.stringify(data.trips)) {
                previous.current = data.trips;
                setTrips(data.trips);
            }
            setError('');
            if (changed) {
                window.dispatchEvent(new Event(VILLAGE_STOCK_CHANGED));
                const {data: initial} = await axios.get('/api/initial-data', {signal: request.signal, loadingScope: false});
                if (!request.signal.aborted && initial.user?.id === userId) useInitialDataStore.getState().setInitialData(initial);
            }
        } catch {
            if (!request.signal.aborted) setError('遠征の状態を取得できませんでした。');
        } finally {
            if (!request.signal.aborted) timer.current = window.setTimeout(refresh, delay);
        }
    }, [userId]);
    useEffect(() => {
        previous.current = []; setTrips([]); setError('');
        void refresh();
        const visible = () => { if (!document.hidden) void refresh(); };
        document.addEventListener('visibilitychange', visible);
        return () => { active.current?.abort(); window.clearTimeout(timer.current); document.removeEventListener('visibilitychange', visible); };
    }, [refresh]);
    return {trips, refresh, error, offset: offset.current};
}
