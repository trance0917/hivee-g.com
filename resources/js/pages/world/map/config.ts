/** Worldマップの共通設定。テスト版 MapSample.tsx の初期値を継承。 */
// 所属村を選ぶまでは梅田を中心に表示する。
export const MAP_CENTER = { lng: 135.486715, lat: 34.699549 } as const;
export const MAP_ZOOM = 13;
// MapLibreのpitchは真上からの角度。値を増やすと地面に近い目線になる。
export const MAP_PITCH = 35;
export const MAP_BEARING = -15;
export const MAP_MIN_ZOOM = 8;
export const MAP_MAX_ZOOM = 14;
export const H3_RESOLUTION = 8;
// 初期ズーム13でのH3セル（解像度8）約1個分の画面上の高さ。
export const HOME_VILLAGE_OFFSET_Y_PX = 100;

// テスト版の minzoom (= H3_RESOLUTION + 3) と同じ値で描画・計算の両方を制御。
export const BG_GRID_MIN_ZOOM = H3_RESOLUTION + 3;
// 白いマスの境界線が消える広域表示でも、村旗はもう1段階残す。
export const VILLAGE_FLAG_MIN_ZOOM = BG_GRID_MIN_ZOOM - 1;

/**
 * .env に VITE_MAPTILER_KEY を設定すると、元コードと同じ base-v4 を表示。
 * 未設定でも開発確認できるよう、MapLibre公式デモ地図へフォールバック。
 * ※公開フロントエンドのキーは利用元ドメイン等で必ず制限する。
 */
const mapTilerKey = import.meta.env.VITE_MAPTILER_KEY;

export const MAP_STYLE_URL = mapTilerKey
    ? `https://api.maptiler.com/maps/aquarelle/style.json?key=${encodeURIComponent(mapTilerKey)}`
    : 'https://demotiles.maplibre.org/style.json';
//aquarelle / base-v4
