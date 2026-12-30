import axios from 'axios';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useCharacters } from '@/stores/useInitialDataStore';
import type { Trip } from '../expeditions/types';

export type WarehouseUsage = { used: number; capacity: number };

// 満杯ちょうどは通常色。妖精のバッグの出発制限とは判定が異なる。
export function isOverCapacity({ used, capacity }: WarehouseUsage) {
    return used > capacity;
}

export function useWarehouseWarning({ userId, bonusDate, gpsReceipt, inventoryOpen, shopOpen, trips }: {
    userId?: number; bonusDate: string; gpsReceipt?: string; inventoryOpen: boolean; shopOpen: boolean; trips: Trip[];
}) {
    const characters = useCharacters();
    // 持ち込み品は予約時には倉庫に残り、合同遠征でも各妖精の出発時に消費される。
    const departures = useMemo(() => trips.flatMap(t => t.members
        .filter(m => m.mine && m.departed_at && !m.settled_at && m.supplies.length)
        .map(m => t.id + '-' + m.id)).join(','), [trips]);
    // 現地収穫では妖精の状態が変わらないため、受取日時を使って倉庫の残数を再取得する。
    const revision = useMemo(() => ({ characters, bonusDate, gpsReceipt, departures }), [characters, bonusDate, gpsReceipt, departures]);
    const [overCapacityOwner, setOverCapacityOwner] = useState<number | null>(null);
    const updateUsage = useCallback((usage: WarehouseUsage) => {
        setOverCapacityOwner(userId && isOverCapacity(usage) ? userId : null);
    }, [userId]);

    useEffect(() => {
        // 帰着・大鷲回収で妖精一覧が同期された時と、報酬受領・ショップ終了後に再判定。
        // インベントリ表示中は明細の応答を共用し、古い集計で上書きしない。
        if (!userId || inventoryOpen || shopOpen) return;
        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            axios.get<WarehouseUsage>('/api/inventory', {
                params: { usage_only: 1 }, signal: controller.signal, loadingScope: false,
            }).then(({ data }) => {
                if (!controller.signal.aborted) updateUsage(data);
            }).catch(() => { /* 通信失敗時は直前の表示を保ち、次の同期時に取り直す。 */ });
        }, 200);
        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [userId, revision, inventoryOpen, shopOpen, updateUsage]);

    return { overCapacity: userId === overCapacityOwner, updateUsage, revision };
}
