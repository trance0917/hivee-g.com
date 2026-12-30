export type TravelPoint = { x: number; y: number; meter: number; hex: string };
export type TravelTrack = { points: TravelPoint[]; headings: number[]; start: number; end: number; reverseFrom?: number; offsets?: number[] };

/** 投影座標はxが東、yが南。GLBの正面（ローカル+Z）が進行方向を向く角度にする。 */
export function makeTravelTrack(points: TravelPoint[], start: number, end: number, reverseFrom?: number, offsets?: number[]): TravelTrack {
    const headings: number[] = [];
    for (let i = 1; i < points.length; i++) {
        const from = points[i - 1];
        const to = points[i];
        // 日付変更線の隣接セルでも地球を一周する補間にならないようにする。
        to.x += Math.round(from.x - to.x);
        headings.push(Math.atan2(to.x - from.x, to.y - from.y));
    }
    return { points, headings, start, end, reverseFrom, offsets };
}

/** 各マスの到着割合から歩いた区間数を求める。移行前の経路は従来の等間隔で再生する。 */
export function routePosition(progress: number, steps: number, offsets?: number[]): number {
    if (!offsets || offsets.length !== steps) return progress * steps;
    if (progress <= 0) return 0;
    // 長い経路でも描画のたびに先頭から走査せず、時間ゼロの区間は飛ばす。
    let low = 0, high = steps;
    while (low < high) {
        const mid = (low + high) >>> 1;
        if (offsets[mid] <= progress) low = mid + 1;
        else high = mid;
    }
    if (low === steps) return steps;
    const from = low === 0 ? 0 : offsets[low - 1];
    return low + (progress - from) / (offsets[low] - from);
}

export function sampleTravelTrack({ points, headings, start, end, reverseFrom, offsets }: TravelTrack, now: number, heights: ReadonlyMap<string, number>) {
    // 経過時間から直接求めるので、非表示タブや再読込の後もコマ数に依存しない。
    const progress = Math.max(0, Math.min(1, (now - start) / (end - start)));
    // 移動途中の撤退は往路と同じ補間を逆再生し、マスの途中からでも位置を連続させる。
    const position = routePosition(reverseFrom === undefined ? progress : reverseFrom * (1 - progress), headings.length, offsets);
    const i = Math.min(Math.floor(position), headings.length - 1);
    const t = position - i;
    const from = points[i];
    const to = points[i + 1];
    // 上りは境界の手前で高度を確保し、下りは境界を越えてから降りる。
    const a = heights.get(from.hex) ?? 0;
    const b = heights.get(to.hex) ?? 0;
    const climb = a < b ? Math.min(1, t * 2) : Math.max(0, t * 2 - 1);
    let heading = headings[i];
    if (i > 0 && t < 0.18) {
        // 曲がり角では区間の最初だけ、前の向きから短い方の角度を通って回る。
        const delta = heading - headings[i - 1];
        heading = headings[i - 1] + Math.atan2(Math.sin(delta), Math.cos(delta)) * (t / 0.18);
    }
    return {
        x: from.x + (to.x - from.x) * t,
        y: from.y + (to.y - from.y) * t,
        meter: from.meter + (to.meter - from.meter) * t,
        height: a + (b - a) * climb * climb * (3 - 2 * climb),
        heading: reverseFrom === undefined ? heading : heading + Math.PI,
        moving: progress < 1,
    };
}
