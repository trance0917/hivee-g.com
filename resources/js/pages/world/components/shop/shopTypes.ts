import type { PendingCharacter } from '@/stores/useInitialDataStore';
import type { WeaponInfo } from '../WeaponDetails';
import type { ItemRarity } from '../itemRarity';

export type Kind = 'topup' | 'item';
type OrderKind = Kind | 'fairy';
export type FairyOffer = { slot: number; code: string; price: number | null; reason: string | null };
export type Product = {
    id: number;
    code: string;
    name: string;
    description: string | null;
    weapon: WeaponInfo | null;
    category: 'equipment' | 'consumable' | 'other';
    filter: string;
    price: number;
    owned_quantity: number;
    image: string;
    rarity: ItemRarity;
};
export type Pack = {
    code: string;
    amount_jpy: number;
    base_coins: number;
    bonus_coins: number;
    bonus_percent: number;
};
export type Catalog = { balance: number; products: Product[]; packs: Pack[]; mock_payments: boolean; fairy_offer: FairyOffer };
export type Intent = { reference: string; kind: OrderKind; code: string; quantity: number; unit_coins?: number };
export type Order = {
    reference: string;
    kind: OrderKind;
    pending_character?: PendingCharacter | null;
    status: 'pending' | 'completed' | 'failed' | 'cancelled';
    provider: string;
    product_name: string;
    quantity: number;
    unit_coins: number;
    amount_jpy: number;
    base_coins: number;
    bonus_percent: number;
    bonus_coins: number;
    created_at: string;
    completed_at: string | null;
    entry: { delta: number; balance_after: number } | null;
};
export const number = (n: number) => n.toLocaleString('ja-JP');
export const yen = (n: number) => number(n) + '円';
export const jst = (date: string) =>
    new Date(date).toLocaleString('ja-JP', { timeZone: 'Asia/Tokyo', hour12: false });
export const historyTitle = (kind: Kind) => (kind === 'topup' ? 'コイン購入履歴' : 'コイン使用履歴');

// HTTPのローカル開発ドメインでも乱数由来のUUIDを作れるようにする。
export function orderReference() {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes, (n) => n.toString(16).padStart(2, '0')).join('');
    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
}

export function pendingIntent(key: string): Intent | null {
    try {
        return JSON.parse(sessionStorage.getItem(key) ?? 'null');
    } catch {
        return null;
    }
}
