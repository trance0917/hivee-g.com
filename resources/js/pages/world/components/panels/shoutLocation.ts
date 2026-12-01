import { latLngToCell } from 'h3-js';

// ブラウザの測位結果を最大30秒だけ再利用する。APIへ渡すのはセルIDだけ。
export function getShoutOrigin(
    resolution: number,
    geolocation: Pick<Geolocation, 'getCurrentPosition'> | undefined = globalThis.navigator?.geolocation,
): Promise<string> {
    return new Promise((resolve, reject) => {
        if (!geolocation) {
            reject(new Error('位置情報を利用できません。HTTPSで開き、位置情報の設定を確認してください。'));
            return;
        }

        geolocation.getCurrentPosition(
            ({ coords }) => {
                try {
                    resolve(latLngToCell(coords.latitude, coords.longitude, resolution));
                } catch {
                    reject(new Error('現在地のマスを確認できませんでした。'));
                }
            },
            ({ code }) => reject(new Error(code === 1
                ? '「叫ぶ」には位置情報の許可が必要です。'
                : '現在地を取得できませんでした。位置情報の設定を確認し、もう一度お試しください。')),
            { enableHighAccuracy: true, maximumAge: 30_000, timeout: 8_000 },
        );
    });
}
