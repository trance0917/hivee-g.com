export type TravelPoint = { x: number; y: number; meter: number };
export type TravelTrack = { points: TravelPoint[]; headings: number[]; start: number; end: number };

/** 投影座標はxが東、yが南。GLBの正面（ローカル+Z）が進行方向を向く角度にする。 */
export function makeTravelTrack(points: TravelPoint[], start: number, end: number): TravelTrack {
    const headings: number[] = [];
    for (let i = 1; i < points.length; i++) {
        const from = points[i - 1];
        const to = points[i];
        // 日付変更線の隣接セルでも地球を一周する補間にならないようにする。
        to.x += Math.round(from.x - to.x);
        headings.push(Math.atan2(to.x - from.x, to.y - from.y));
    }
    return { points, headings, start, end };
}

export function sampleTravelTrack({ points, headings, start, end }: TravelTrack, now: number) {
    // 経過時間から直接求めるので、非表示タブや再読込の後もコマ数に依存しない。
    const progress = Math.max(0, Math.min(1, (now - start) / (end - start)));
    const position = progress * headings.length;
    const i = Math.min(Math.floor(position), headings.length - 1);
    const t = position - i;
    const from = points[i];
    const to = points[i + 1];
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
        heading,
        moving: progress < 1,
    };
}
