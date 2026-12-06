import { useState } from 'react';
import { WeaponDetails, type WeaponInfo } from '../WeaponDetails';

export const categories = { all: 'すべて', harvest: '収穫物', equipment: '装備品', consumable: '消耗品', other: 'その他' };
const grades = { normal: ['ノーマル', 1], rare: ['レア', 2], super_rare: ['スーパーレア', 3], epic: ['エピック', 4] } as const;
const compact = new Intl.NumberFormat('en', { notation: 'compact', maximumFractionDigits: 2 });
export type InventoryItem = {
    key: string; item_id: number; category: Exclude<keyof typeof categories, 'all'>; code: string; name: string;
    rarity: keyof typeof grades; quantity: string; description: string | null; wearer?: string | null; weapon?: WeaponInfo;
    use_effect?: { amount: number; seconds: number | null; code?: string; transfer?: string } | null;
};

function Art({ item, large = false }: { item: InventoryItem; large?: boolean }) {
    const [missing, setMissing] = useState(false);
    if (['warehouse_expansion_ticket', 'village_transfer_reset_ticket'].includes(item.code)) return <span className="placeholder" aria-hidden="true"><span className="ticket">{item.code === 'warehouse_expansion_ticket' ? '拡張券' : '移籍券'}</span></span>;
    if (missing) return <span className="placeholder" aria-hidden="true">◇</span>;
    return <img className={large ? 'hero' : undefined} alt="" onError={() => setMissing(true)}
        src={'/assets/images/items/' + encodeURIComponent(item.category) + '/' + encodeURIComponent(item.code) + '.webp'} />;
}

function Diamonds({ item }: { item: InventoryItem }) {
    if (item.code === 'arca') return null;
    return <span className="gems" aria-hidden="true">{Array.from({ length: grades[item.rarity][1] }, (_, i) => <i key={i} />)}</span>;
}

export function ItemTile({ item, selected, onSelect }: { item: InventoryItem; selected: boolean; onSelect: () => void }) {
    const currency = item.code === 'arca';
    const count = BigInt(item.quantity);
    const badge = currency ? compact.format(count) : count > 1 ? '×' + count.toLocaleString('ja-JP') : '';
    return <button type="button" className={'item' + (currency ? ' currency' : '')}
        aria-label={[item.name, !currency && grades[item.rarity][0], badge, item.wearer && '装備中'].filter(Boolean).join('、')}
        data-rarity={currency ? undefined : item.rarity} aria-pressed={selected} onClick={onSelect}>
        <span className="icon"><Art item={item} /><Diamonds item={item} />
            {badge && <span className="quantity">{badge}</span>}
            {item.wearer && <span className="worn">装備中</span>}
        </span><span className="name">{item.name}</span>
    </button>;
}

export function ItemDetails({ item, busy, onUse }: { item: InventoryItem; busy: boolean; onUse: () => void }) {
    const currency = item.code === 'arca';
    return <section className="detail" aria-label="アイテム詳細">
        <div className={'art' + (currency ? ' currency' : '')} data-rarity={currency ? undefined : item.rarity}>
            <Art key={item.code} item={item} large /><Diamonds item={item} />
        </div>
        <p className="meta">{currency ? '通貨' : categories[item.category]}
            {!currency && <span className="grade" data-rarity={item.rarity}>{grades[item.rarity][0]}</span>}
        </p>
        <h3 className="text-lg font-semibold">{currency ? BigInt(item.quantity).toLocaleString('ja-JP') + ' アルカ' : item.name}</h3>
        {item.wearer && <p className="owner"><span>装備者</span>{item.wearer}</p>}
        {item.description && <p className="description">{item.description}</p>}
        {item.weapon && <div className="description"><WeaponDetails weapon={item.weapon} /></div>}
        {item.use_effect && <button type="button" className="mt-3 rounded border border-amber-800/40 bg-amber-100 px-4 py-1.5 text-sm hover:bg-amber-200"
            disabled={busy} onClick={onUse}>1個使う</button>}
    </section>;
}
