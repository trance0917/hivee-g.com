export function travelDuration(seconds: number): string {
    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor(seconds % 3600 / 60);
    const parts: string[] = [];
    if (hours > 0) parts.push(hours + '時間');
    if (minutes > 0) parts.push(minutes + '分');
    if (seconds % 60 > 0 || parts.length === 0) parts.push(seconds % 60 + '秒');
    return parts.join('');
}
