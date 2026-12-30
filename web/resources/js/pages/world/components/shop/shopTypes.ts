import type { PendingCharacter } from '@/stores/useInitialDataStore';
import type { WeaponInfo } from '../WeaponDetails';
import type { ItemRarity } from '../itemRarity';

export type Kind = 'topup' | 'item';
// 失効はサーバーだけが起票する。決済URLは注文開始の応答にのみ含まれる。
type OrderKind = Kind | 'fairy' | 'bundle' | 'bulk' | 'gacha' | 'expiry';
export type BundleItem = {id:number; name:string; code:string; category:string; rarity:ItemRarity; quantity:number};
export type GachaPrize = Omit<BundleItem, 'quantity'> & { chance_bp:number };
export type Gacha = {code:string; name:string; price:number; quote:string; days_left:number|null; prizes:GachaPrize[]};
export type Bundle = {code:string; name:string; image:string; price:number; quote:string; note:string|null;
    purchase_limit:number|null; remaining:number|null; days_left:number|null; ends_on:string|null; contents:BundleItem[]};
export type FairyOffer = { slot: number; code: string; price: number | null; reason: string | null };
export type BulkOffer = { size: number; regular_price: number; price: number };
export type Product = {
    id: number;
    code: string;
    name: string;
    description: string | null;
    weapon: WeaponInfo | null;
    category: 'equipment' | 'consumable' | 'other';
    filter: string;
    // 討伐用品は単品・10個セットともに1個分の効果を表示する。
    boss_effect: string | null;
    price: number;
    owned_quantity: number;
    bulk_offer: BulkOffer | null;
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
export type Catalog = { balance: number; paid_balance: number; gachas: Gacha[]; products: Product[]; bundles: Bundle[]; packs: Pack[]; mock_payments: boolean; stripe_payments: boolean; fairy_offer: FairyOffer;
    lots: {remaining:number; expires_at:string}[]; legacy_paid:number };
export type Intent = { reference: string; kind: Exclude<OrderKind,'expiry'>; code: string; quantity: number; unit_coins?: number; quote?: string; amount_jpy?: number; bonus_coins?: number };
export type Order = {
    // 本人の未払い注文で支払いを再開できるとサーバーが確認したときだけ付く。
    can_resume?: boolean;
    checkout_url?: string;
    product_code: string;
    reference: string;
    kind: OrderKind;
    bundle_details?: {contents:BundleItem[]; note:string|null} | null;
    gacha_details?: {prizes:GachaPrize[]; wins:number[]} | null;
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

// 一覧に戻る操作で、別の明細や通信エラーで未確認の注文を破棄しない。
export function finishOrderReview(key: string, reference: string, confirmed: string | undefined, missing: string | null) {
    if (reference !== confirmed && reference !== missing) return;
    if (pendingIntent(key)?.reference === reference) sessionStorage.removeItem(key);
}

// 決済先URLを受け取った注文だけを、通信が途切れて成否不明の注文と区別する。URL自体は保存しない。
export type PendingIntent = Intent & { checkoutOpened?: boolean };

export function pendingIntent(key: string): PendingIntent | null {
    try {
        return JSON.parse(sessionStorage.getItem(key) ?? 'null');
    } catch {
        return null;
    }
}

// ブラウザで戻ったときだけプランを復元する。決済後の戻りURLや履歴は従来どおり明細を表示する。
export function canRestoreCheckout(receiptRef: string | null, pending: PendingIntent | null, order: Order) {
    return !receiptRef && pending?.checkoutOpened === true && pending.kind === 'topup'
        && order.reference === pending.reference && order.kind === 'topup' && order.provider === 'stripe'
        && order.status === 'pending' && order.can_resume === true;
}

// 別プランを選んだ場合や販売条件が変わった場合には、古い金額の決済へ進めない。
export function matchesCheckout(pack: Pack, order: Order | null) {
    return order !== null && pack.code === order.product_code && pack.amount_jpy === order.amount_jpy
        && pack.base_coins === order.base_coins && pack.bonus_coins === order.bonus_coins
        && pack.bonus_percent === order.bonus_percent;
}
