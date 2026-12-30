import paths from '../../../boss-assets.json' with { type: 'json' };

// 保存済みの開催コードと素材名を分け、地図・討伐画面・管理画面で同じ対応表を使う。
const bossPaths: Readonly<Record<string, string>> = paths;

export function bossAssetUrl(code: string, extension: 'glb' | 'webp') {
    return bossPaths[code] + '.' + extension;
}
