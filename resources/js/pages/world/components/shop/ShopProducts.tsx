import { useState } from 'react';
import { WeaponAffinity } from '../WeaponDetails';
import CoinAmount from './CoinAmount';
import { ItemThumbnail } from '../ItemArtwork';
import { number, type FairyOffer, type Product, type Kind } from './shopTypes';

const categories = { all: 'すべて', equipment: '装備品', consumable: '消耗品', other: 'その他' } as const;
type Category = keyof typeof categories;
const filters: Record<Exclude<Category, 'all'>, Record<string, string>> = {
    equipment: { weapon: '武器', head: '頭', body: '服', arms: '腕', feet: '靴', amulet: 'アミュレット', belt: 'ベルト' },
    consumable: { character: 'キャラクター', tree: '精霊樹', user: 'ユーザー' },
    other: { souvenir: '記念品', exchange: '交換品' },
};
export function ShopProducts({
    products,
    fairyOffer,
    onAddFairy,
    onPick,
    onHistory,
}: {
    products: Product[];
    fairyOffer: FairyOffer;
    onAddFairy: () => void;
    onPick: (p: Product) => void;
    onHistory: (kind: Kind) => void;
}) {
    const [category, setCategory] = useState<Category>('all');
    const [sub, setSub] = useState('all');
    const visible = products.filter(
        (p) => (category === 'all' || p.category === category) && (sub === 'all' || p.filter === sub),
    );
    return (
        <>
            <div className="shop-category-row">
                <div role="group" aria-label="商品カテゴリ" className="shop-filters">
                    {Object.entries(categories).map(([key, name]) => (
                        <button
                            key={key}
                            aria-pressed={category === key}
                            onClick={() => {
                                setCategory(key as Category);
                                setSub('all');
                            }}
                        >
                            {name}
                        </button>
                    ))}
                </div>
                <button className="shop-add-fairy" disabled={fairyOffer.price === null} onClick={onAddFairy}>
                    妖精の追加
                    {fairyOffer.price === null && <small>{fairyOffer.reason}</small>}
                </button>
            </div>
            {category !== 'all' && (
                <div className="shop-sub">
                    {category === 'equipment' && <small>キャラクターの装備部位</small>}
                    <div role="group" aria-label="商品の絞り込み" className="shop-filters">
                        {Object.entries({ all: 'すべて', ...filters[category] }).map(([key, name]) => (
                            <button key={key} aria-pressed={sub === key} onClick={() => setSub(key)}>
                                {name}
                            </button>
                        ))}
                    </div>
                </div>
            )}
            <div className="shop-list" aria-label="販売商品">
                {visible.map((p) => (
                    <button key={p.code} className="shop-row" onClick={() => onPick(p)}>
                        <ItemThumbnail item={p} className="size-[52px]" />
                        <span className="grow">
                            <b>{p.name}</b>
                            <small>
                                {categories[p.category]} · {filters[p.category][p.filter]}
                            </small>
                            <small>所有：{number(p.owned_quantity)}個</small>
                            {p.weapon && <WeaponAffinity weapon={p.weapon} />}
                        </span>
                        <strong><CoinAmount amount={p.price}/></strong>
                        <span aria-hidden="true">›</span>
                    </button>
                ))}
                {!visible.length && <p className="py-8 text-center">この分類の商品は準備中です。</p>}
            </div>
            <footer className="shop-history-links" aria-label="ショップの履歴">
                <button onClick={() => onHistory('topup')}>コイン購入履歴</button>
                <button onClick={() => onHistory('item')}>コイン使用履歴</button>
            </footer>
        </>
    );
}
