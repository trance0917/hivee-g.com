import { Fragment, useState } from 'react';
import { SalesDisclosureLink } from '@/components/LegalLinks';
import { WeaponAffinity } from '../WeaponDetails';
import CoinAmount from './CoinAmount';
import BulkPrice from './BulkPrice';
import { ItemThumbnail } from '../ItemArtwork';
import { number, type BulkOffer, type Bundle, type FairyOffer, type Product, type Kind, type Gacha } from './shopTypes';
import { availability } from './BundleDetails';

const categories = { all: 'すべて', gacha: 'ガチャ', bundle: 'セット品', equipment: '装備品', consumable: '消耗品', other: 'その他' } as const;
type Category = keyof typeof categories;
const filters: Record<Exclude<Category, 'all'|'bundle'|'gacha'>, Record<string, string>> = {
    equipment: { weapon: '武器', head: '頭', body: '服', arms: '腕', feet: '靴', amulet: 'アミュレット', belt: 'ベルト' },
    consumable: { character: 'キャラクター', boss: 'ボス討伐', tree: '精霊樹', user: 'ユーザー' },
    other: { souvenir: '記念品', exchange: '交換品' },
};
function ProductRow({ product, offer, onPick }: { product: Product; offer?: BulkOffer; onPick: () => void }) {
    return <button className="shop-row" onClick={onPick}>
        <ItemThumbnail item={product} className="size-[52px] shrink-0" />
        <span className="min-w-0 grow">
            <b>{product.name}{offer && '×' + offer.size}</b>
            {/* 同じ系統の討伐用品を、商品を開かずに効果量で比較できるようにする。 */}
            <small>{product.boss_effect
                ? <>ボス討伐 · {offer && '1個あたり'}{product.boss_effect}</>
                : <>{categories[product.category]} · {filters[product.category][product.filter]}</>}</small>
            <small>所有：{number(product.owned_quantity)}個</small>
            {product.weapon && <WeaponAffinity weapon={product.weapon} />}
        </span>
        {offer ? <BulkPrice regular={offer.regular_price} discounted={offer.price}/> : <strong><CoinAmount amount={product.price}/></strong>}
        <span aria-hidden="true">›</span>
    </button>;
}

export function ShopProducts({
    products,
    bundles, onBundle,
    gachas, onGacha,
    fairyOffer,
    onAddFairy,
    onPick,
    onHistory,
}: {
    products: Product[];
    bundles: Bundle[];
    gachas: Gacha[];
    onGacha: (g: Gacha) => void;
    onBundle: (b: Bundle) => void;
    fairyOffer: FairyOffer;
    onAddFairy: () => void;
    onPick: (p: Product, bulk: boolean) => void;
    onHistory: (kind: Kind) => void;
}) {
    const [category, setCategory] = useState<Category>('all');
    const [sub, setSub] = useState('all');
    const visible = products.filter(
        (p) => (category === 'all' || p.category === category) && (sub === 'all' || p.filter === sub),
    );
    const visibleBundles = category === 'all' || category === 'bundle' ? bundles : [];
    const visibleGachas = category === 'all' || category === 'gacha' ? gachas : [];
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
            {category !== 'all' && category !== 'bundle' && category !== 'gacha' && (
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
                {visibleGachas.map(g => <button key={g.code} className="shop-row" onClick={() => onGacha(g)}>
                    <ItemThumbnail item={g.prizes[0]} className="size-[52px]"/>
                    <span className="grow"><b>{g.name}</b>{g.days_left !== null && <small>あと{number(g.days_left)}日</small>}</span>
                    <strong>1回 <CoinAmount amount={g.price}/></strong><span aria-hidden="true">›</span>
                </button>)}
                {visibleBundles.map(b => <button key={b.code} className="shop-row" onClick={() => onBundle(b)}>
                    <img className="size-[52px] shrink-0 object-contain" src={b.image} alt=""/>
                    <span className="grow"><b>{b.name}</b>{b.note && <small>{b.note}</small>}
                        <small>{availability(b)}</small></span>
                    <strong><CoinAmount amount={b.price}/></strong><span aria-hidden="true">›</span>
                </button>)}
                {visible.map(p => <Fragment key={p.code}>
                    <ProductRow product={p} onPick={() => onPick(p, false)}/>
                    {p.bulk_offer && <ProductRow product={p} offer={p.bulk_offer} onPick={() => onPick(p, true)}/>}
                </Fragment>)}
                {!visible.length && !visibleBundles.length && !visibleGachas.length && <p className="py-8 text-center">
                    {category === 'gacha' ? '現在開催中のガチャはありません。' : 'この分類の商品は準備中です。'}
                </p>}
            </div>
            {/* 一覧では販売条件だけを履歴の左に置き、狭い画面でも履歴2件はまとめて折り返す。 */}
            <footer className="shop-history-links" aria-label="販売条件とコイン履歴">
                <SalesDisclosureLink />
                <span className="inline-flex gap-3">
                    <button onClick={() => onHistory('topup')}>コイン購入履歴</button>
                    <button onClick={() => onHistory('item')}>コイン使用履歴</button>
                </span>
            </footer>
        </>
    );
}
