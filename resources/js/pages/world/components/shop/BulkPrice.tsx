import CoinAmount from './CoinAmount';

export default function BulkPrice({ regular, discounted, count = 1 }: {
    regular: number; discounted: number; count?: number;
}) {
    return <span className="shop-bulk-price">
        <span className="shop-bulk-amounts">
            <del><span className="sr-only">通常価格 </span><CoinAmount amount={regular * count}/></del>
            <strong><span className="sr-only">割引価格 </span><CoinAmount amount={discounted * count}/></strong>
        </span>
        <span className="shop-bulk-off">{Math.round((regular - discounted) / regular * 100)}%OFF</span>
    </span>;
}
