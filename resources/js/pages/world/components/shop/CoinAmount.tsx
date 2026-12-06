import { number } from './shopTypes';

/** 金額の数字を主に見せ、単位だけを小さく表示する。 */
export default function CoinAmount({amount}: {amount: number}) {
    return <>{number(amount)} <span className="shop-coin-unit">コイン</span></>;
}
