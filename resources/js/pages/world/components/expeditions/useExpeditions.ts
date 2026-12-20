import axios from 'axios';
import {bossActivityAt,useBossBoard,type BossJourney} from '../bosses/state';
import { useCallback, useEffect, useRef, useState } from 'react';
import type { Trip } from './types';
import { VILLAGE_STOCK_CHANGED } from '../../villageStockEvents';
import { useInitialDataStore } from '@/stores/useInitialDataStore';

export function useExpeditions(userId?: number) {
    const [trips, setTrips] = useState<Trip[]>([]);
    const [unreadCount, setUnreadCount] = useState(0);
    const [hasOlderResults, setHasOlderResults] = useState(false);
    const [error, setError] = useState('');
    const timer = useRef<number>(0);
    const arrivalTimer = useRef<number>(0);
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
            const { data } = await axios.get<{ bosses?: BossJourney[]; trips: Trip[]; now: string; unread_count: number; has_older_results: boolean }>('/api/expeditions', { signal: request.signal, loadingScope: false });
            if (request.signal.aborted) return;
            setUnreadCount(data.unread_count);
            setHasOlderResults(data.has_older_results);
            const now = Date.parse(data.now);
            offset.current = now - Date.now();
            const deadlines = data.trips.flatMap(t => [
                t.next_at, ...t.members.filter(m => m.mine && m.departed_at && !m.awaiting_host && !m.settled_at).map(m => m.arrives_at),
            ]).flatMap(at => at && Date.parse(at) >= now ? [Date.parse(at) - now + 150] : []);
            delay = Math.max(300, Math.min(delay, ...deadlines));
            const changed = data.trips.some(t => t.members.some(m => m.mine && m.settled_at && !previous.current.find(p => p.id === t.id)?.members.some(p => p.id === m.id && p.settled_at))
                || (t.state === 'harvesting' || t.state === 'returning' || t.state === 'done')
                && !previous.current.some(p => p.id === t.id && p.state === t.state));
            // 討伐帰着でも荷物・EXPを再取得。派遣に変化がなければ地図の再描画を避ける。
            const bosses = data.bosses ?? [];
            const before = useBossBoard.getState().active;
            const bossChanged = bosses.length !== before.length || bosses.some((row, i) =>
                row.character_id !== before[i].character_id || row.event_id !== before[i].event_id
                || row.sent_at !== before[i].sent_at || row.returns_at !== before[i].returns_at);
            // 到着だけならサーバーに再照会しない。手動帰還や次回同期で古いタイマーを差し替える。
            window.clearTimeout(arrivalTimer.current);
            function syncJourneys() {
                const at = Date.now() + offset.current;
                const current = bosses.map(row => bossActivityAt(row, at));
                if (JSON.stringify(current) !== JSON.stringify(useBossBoard.getState().active)) {
                    useBossBoard.setState({active:current});
                }
                const next = Math.min(...current.filter(row => row.phase === 'bossOutbound').map(row => row.arrives_at * 1000));
                if (Number.isFinite(next)) arrivalTimer.current = window.setTimeout(syncJourneys, next - at);
            }
            syncJourneys();
            for (const row of bosses) {
                const due = row.returns_at ?? row.next_at;
                if (due && due * 1000 > now) delay = Math.min(delay, due * 1000 - now + 500);
            }
            if (JSON.stringify(previous.current) !== JSON.stringify(data.trips)) {
                previous.current = data.trips;
                setTrips(data.trips);
            }
            setError('');
            if (changed || bossChanged) {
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
        previous.current = []; setTrips([]); setError(''); setUnreadCount(0); setHasOlderResults(false);
        useBossBoard.setState({selected:null,active:[]});
        void refresh();
        const visible = () => { if (!document.hidden) void refresh(); };
        document.addEventListener('visibilitychange', visible);
        return () => { active.current?.abort(); window.clearTimeout(timer.current); window.clearTimeout(arrivalTimer.current); document.removeEventListener('visibilitychange', visible); };
    }, [refresh]);
    const markRead = async (id: number, characterIds: number[]) => {
        const {data} = await axios.put('/api/expeditions/'+id+'/result/read', {character_ids:characterIds}, {loadingScope:false});
        if (useInitialDataStore.getState().user?.id !== userId) return;
        setUnreadCount(data.unread_count);
        await refresh();
    };
    return {trips, refresh, markRead, unreadCount, hasOlderResults, error, offset: offset.current};
}
