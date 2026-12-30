import { useState } from 'react';
import { ItemThumbnail } from '../ItemArtwork';
import CoinAmount from './CoinAmount';
import { type Gacha } from './shopTypes';

export default function GachaDetails({ offer, balance, busy, draw }: {
    offer: Gacha; balance: number; busy: boolean; draw: (count: 1 | 10) => void;
}) {
    const [count, setCount] = useState<1 | 10>(1);
    const cost = offer.price * (count === 10 ? 9 : 1);
    return <>
        <h3 className="mt-2 text-lg font-bold">{offer.name}</h3>
        {offer.days_left !== null && <p className="text-sm text-amber-800">あと{offer.days_left}日</p>}
        <h4 className="mt-3 font-semibold">抽選内訳</h4>
        <ul className="shop-list" aria-label="景品別の提供割合">
            {offer.prizes.map(p => <li key={p.id} className="flex items-center gap-3 border-b border-amber-800/15 py-2">
                <ItemThumbnail item={p} className="size-9"/><span className="grow">{p.name}</span>
                <span className="tabular-nums">{p.chance_bp / 100}%</span>
            </li>)}
        </ul>
        <p className="my-2 text-sm">有料残高　<CoinAmount amount={balance}/></p>
        <div role="group" aria-label="抽選回数" className="shop-filters">
            <button aria-pressed={count === 1} disabled={busy} onClick={() => setCount(1)}>1回　<CoinAmount amount={offer.price}/></button>
            <button aria-pressed={count === 10} disabled={busy} onClick={() => setCount(10)}>10連　<CoinAmount amount={offer.price * 9}/>（9回分）</button>
        </div>
        <div className="shop-actions">
            {cost > balance && <span role="status">有料コインが足りません。</span>}
            <button className="world-primary-button" disabled={busy || cost > balance} onClick={() => draw(count)}>
                有料{cost.toLocaleString('ja-JP')}コインで{count === 10 ? '10連' : '1回'}引く
            </button>
        </div>
    </>;
}
