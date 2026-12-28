import axios from 'axios';
import { latLngToCell } from 'h3-js';
import { H3_RESOLUTION } from '../map/config';
import type { GpsFix } from '../map/gpsHarvestView';
import type { ItemRarity } from './itemRarity';

type Site = { name: string; terrain_name: string };
export type LocalItem = { code: string; name: string; category_code: string; rarity: ItemRarity };
export type HarvestPreview = Site & HarvestStatus & {
    hex_id: string; personal_bps: number; tree_bps: number; warehouse_full: boolean;
    // 測位後は現地の地形に対する本人の補正と、サーバーで補正済みの率を使う。
    terrain_bonus_percent: number;
    special_items: LocalItem[];
};
export type HarvestReceipt = Site & {
    harvested_at: string; personal_gain_bps: number; tree_gain_bps: number;
    rewards: {
        item_id: number; code: string; name: string; category: string; rarity: ItemRarity;
        // 発見時に限り宝箱の名前が付く。
        treasure?: string; quantity: number; village_bonus: boolean; mastery_bonus: 'personal' | 'tree' | null; is_new?: boolean;
    }[];
};
export type HarvestStatus = {
    // 共通の期限と今回確認したマスだけの期限。座標なしの状態照会ではマスの期限は返らない。
    cell_available_at: string | null;
    server_time: string; next_available_at: string | null; last_result: HarvestReceipt | null;
    drop_rates: Record<ItemRarity, number>;
};

const endpoint = '/api/world/gps-harvest';

// 別タブでアカウントが変わった場合、異なるユーザーで収穫しないようにする。
function options(owner: number, signal: AbortSignal) {
    return { signal, loadingScope: false as const, timeout: 15_000, headers: { 'X-World-User-Id': String(owner) } };
}

export async function getHarvestStatus(owner: number, signal: AbortSignal) {
    return (await axios.get<HarvestStatus>(endpoint, options(owner, signal))).data;
}

// 緯度・経度は確認時と収穫時に毎回測位し、GPS画面を閉じたらストアや地図・URLには残さない。
function locate(): Promise<GeolocationPosition> {
    return new Promise((resolve, reject) => {
        if (!navigator.geolocation) return reject(new Error('この環境では測位できません。HTTPSで開き、位置情報の設定をご確認ください。'));
        navigator.geolocation.getCurrentPosition(resolve, error => {
            const message = error.code === 1 ? '位置情報が許可されていません。ブラウザの設定をご確認ください。'
                : error.code === 3 ? '測位が時間切れになりました。電波の届く場所でもう一度お試しください。'
                : '現在地を確認できませんでした。端末の位置情報の設定をご確認ください。';
            reject(new Error(message));
        }, { enableHighAccuracy: true, maximumAge: 0, timeout: 12_000 });
    });
}

export async function localHarvest(owner: number, signal: AbortSignal, hex: string | undefined,
    onFix: (fix: GpsFix) => void, onCommit: () => void) {
    const { coords, timestamp } = await locate();
    // getCurrentPosition は中断できない。閉じた後に測位が完了しても通信を開始しない。
    signal.throwIfAborted();
    const { latitude, longitude, accuracy } = coords;
    if (!(accuracy > 0 && accuracy <= 100)) {
        throw new Error('測位の誤差が大きいため、マスを特定できません。正確な位置情報を有効にして再度お試しください。');
    }
    const position = { latitude, longitude, accuracy, measured_at: Math.floor(timestamp) };
    onFix({ point: [longitude, latitude], accuracy });
    // 境界を越えていたら消費せず、新しい青枠の確定を待つ。最終判定は常にサーバーに任せる。
    if (!hex || latLngToCell(latitude, longitude, H3_RESOLUTION) !== hex) {
        return (await axios.post<HarvestPreview>(endpoint + '/preview', position, options(owner, signal))).data;
    }

    // 確認したマスを一緒に送る。サーバーが新しい測位から求めたマスと異なる場合は再確認する。
    onCommit();
    return (await axios.post<HarvestStatus>(endpoint, { ...position, hex_id: hex, request_id: crypto.randomUUID() }, options(owner, signal))).data;
}

export function harvestError(error: unknown): string {
    if (!axios.isAxiosError(error)) return error instanceof Error ? error.message : '現在地を確認できませんでした。';
    const status = error.response?.status;
    if (status === 401 || status === 419) return 'ログイン状態が変わりました。ページを開き直してください。';
    if (status === 429) return 'しばらく待ってから再度お試しください。';
    const message = error.response?.data?.message;
    if (status && status < 500 && typeof message === 'string') return message;
    return '通信できませんでした。電波の状態を確認してください。';
}
