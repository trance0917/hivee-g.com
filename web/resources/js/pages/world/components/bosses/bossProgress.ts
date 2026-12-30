import { cellToLatLng, isValidCell } from 'h3-js';
import type { ActiveBoss, Detail } from './state';

// 全国一覧から移動する座標は地図上のピンと同じH3中心。MapLibreには経度を先に渡す。
export function bossCenter({hex, lat, lng}: Pick<ActiveBoss, 'hex'|'lat'|'lng'>): [number, number] {
    const [y, x] = isValidCell(hex) ? cellToLatLng(hex) : [lat, lng];
    return [x, y];
}

// 端末とサーバーの時計がずれても、一覧の再取得を待たず終了時刻ちょうどで取り除く。
export function activeBossesAt(events: ActiveBoss[], now: number) {
    return events.filter(event => event.hp > 0 && event.starts_at <= now && now < event.ends_at);
}

// 派遣確定時の Dispatch と同じ順序で、地形を含む全倍率を掛けた後に一度だけ切り捨てる。
export function bossHit(level: number, weapon: number, fruit: number, affinity: number, terrain: number) {
    const power = (18 + 2 * level) * (100 + weapon) * (100 + fruit) * affinity * (100 + terrain);
    return Math.max(1, Math.floor(power / 100_000_000));
}

// 戦績・個人順位・村別順位で、抽選条件に未到達の値を切り上げない。
export function contributionPercent(damage: number, maxHp: number) {
    return (Math.floor(damage * 10000 / maxHp) / 100).toFixed(2);
}

// 既存の定期更新と自然回復を1本のタイマーにまとめる。HP自体はサーバーで判定する。
export function nextBossPoll({event, now, party, fairies}: Detail) {
    const tick = event.next_at;
    const due = [tick, event.starts_at, ...party.map(s => s.returns_at ?? s.arrives_at)].filter(t => t > now);
    const normalDelay = event.ended_at || tick <= now
        ? 4000 : Math.min(30000, (Math.min(...due) - now) * 1000 + 800);
    const recovery = event.ended_at ? Infinity
        : Math.min(...fairies.map(f => f.next_recovery_at ?? Infinity));
    const recoveryDelay = Math.max(0, recovery - now) * 1000;
    return {
        delay: Math.min(normalDelay, recoveryDelay + 800),
        statusOnly: event.starts_at <= now && recoveryDelay > normalDelay
            && !party.some(s => s.returns_at && !s.settled_at),
    };
}
