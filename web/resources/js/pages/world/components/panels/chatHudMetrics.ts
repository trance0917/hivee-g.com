// キーボード表示時にゲーム画面の高さ自体が縮む端末では、すでに縮んだ分を二重に差し引かない。
export function chatViewport(parentBottom: number, viewportTop: number, viewportHeight: number) {
    const visible = Math.max(0, Math.min(viewportHeight, parentBottom - viewportTop));
    return {height:visible, inset:Math.max(0, parentBottom - viewportTop - visible)};
}

// 次の戦闘はサーバーの予定時刻を基準にする。秒数を引き続けず、バックグラウンド復帰時も現在時刻から計算する。
export function combatCountdown(nextAt: number, now: number) {
    const seconds = Math.ceil((nextAt - now) / 1000);
    if (seconds <= 0) return '戦闘結果を集計中';
    const hours = Math.floor(seconds / 3600);
    const parts = [Math.floor(seconds / 60) % 60, seconds % 60];
    if (hours > 0) parts.unshift(hours);
    return '次の戦闘まで ' + parts.map(value=>String(value).padStart(2,'0')).join(':');
}
