import axios from 'axios';
import { useInitialDataStore } from '@/stores/useInitialDataStore';
import { useEffect, useId, useRef, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import PanelFrame from '../panels/PanelFrame';
import { ShopProducts } from './ShopProducts';
import { WeaponDetails } from '../WeaponDetails';
import { History, Receipt } from './ShopOrders';
import {
    yen,
    number,
    historyTitle,
    orderReference,
    pendingIntent,
    type Catalog,
    type Kind,
    type Order,
    type Pack,
    type Product,
    type Intent,
} from './shopTypes';
import CoinAmount from './CoinAmount';
import { ItemThumbnail } from '../ItemArtwork';
import './shop.css';

type Page = 'shop' | 'packs' | 'product' | 'history' | 'fairy';

// POSTの応答と取引番号からの復帰で同じ選択画面を開く。初期ロード時はAPIから同じ枠が届く。
function resumeFairy(order: Order, userId: number) {
    const store = useInitialDataStore.getState();
    if (order.kind !== 'fairy' || !order.pending_character || store.user?.id !== userId) return false;
    store.setInitialData({ ...store.initData, pending_character: order.pending_character });
    return true;
}
export default function ShopModal({ userId, onClose }: { userId: number; onClose: () => void }) {
    const dialog = useRef<HTMLDialogElement>(null);
    const sending = useRef(false);
    const scope = useId();
    const [params, setParams] = useSearchParams();
    const storageKey = 'hivee.shop.pending.' + userId;
    const ref = params.get('shop_order');
    const [page, setPage] = useState<Page>('shop');
    const [catalog, setCatalog] = useState<Catalog | null>(null);
    const [pack, setPack] = useState<Pack | null>(null);
    const [product, setProduct] = useState<Product | null>(null);
    const [qty, setQty] = useState(1);
    const [kind, setKind] = useState<Kind>('topup');
    const [order, setOrder] = useState<Order | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [purchaseError, setPurchaseError] = useState('');
    const [version, reload] = useState(0);
    const [missing, setMissing] = useState(false);
    const pending = pendingIntent(storageKey);
    // 送信前から残っていた注文だけを復元する。進行中のPOSTを先回りしてGETしない。
    const [restored, setRestored] = useState(() => pendingIntent(storageKey)?.reference);
    const reference = ref || restored;
    const fairyPrice = catalog?.fairy_offer.price ?? null;

    useEffect(() => {
        const d = dialog.current;
        d?.showModal();
        return () => d?.close();
    }, []);
    function showReceipt(id: string | null) {
        setParams(
            (old) => {
                const next = new URLSearchParams(old);
                if (id) next.set('shop_order', id);
                else next.delete('shop_order');
                next.set('shop', '1');
                return next;
            },
            { replace: true },
        );
    }
    useEffect(() => {
        const controller = new AbortController();
        setError('');
        setMissing(false);
        setOrder(null);
        // 戻りURLや再読み込みはGETだけ。未確定時にも自動で新しい決済を開始しない。
        if (reference) {
            axios
                .get<Order>('/api/shop/orders/' + encodeURIComponent(reference), {
                    signal: controller.signal,
                    loadingScope: scope,
                })
                .then(({ data }) => {
                    if (!controller.signal.aborted) {
                        setOrder(data);
                        if (resumeFairy(data, userId)) {
                            if (data.reference === pendingIntent(storageKey)?.reference) sessionStorage.removeItem(storageKey);
                            showReceipt(null);
                            return;
                        }
                        if (data.reference === pendingIntent(storageKey)?.reference && ref === data.reference)
                            sessionStorage.removeItem(storageKey);
                    }
                })
                .catch((cause) => {
                    if (!controller.signal.aborted) {
                        setMissing(cause.response?.status === 404);
                        setError(
                            cause.response?.status === 404
                                ? '注文を確認できませんでした。'
                                : '取引の状態を取得できませんでした。',
                        );
                    }
                });
        } else {
            axios
                .get<Catalog>('/api/shop', { signal: controller.signal, loadingScope: scope })
                .then(({ data }) => {
                    if (!controller.signal.aborted) setCatalog(data);
                })
                .catch(() => {
                    if (!controller.signal.aborted) setError('ショップの読み込みに失敗しました。');
                });
        }
        return () => controller.abort();
    }, [reference, ref, userId, storageKey, scope, version]);

    function back() {
        if (sending.current) return;
        if (reference && reference === pendingIntent(storageKey)?.reference && order)
            sessionStorage.removeItem(storageKey);
        if (reference) showReceipt(null);
        setRestored(undefined);
        setOrder(null);
        setError('');
        setPurchaseError('');
        setPage('shop');
    }
    async function purchase(intent: Intent) {
        if (sending.current) return;
        const unresolved = pendingIntent(storageKey);
        if (unresolved && unresolved.reference !== intent.reference) {
            showReceipt(unresolved.reference);
            return;
        }
        sending.current = true;
        setBusy(true);
        setError('');
        setPurchaseError('');
        try {
            // 応答が途切れても同じ取引番号で再開する。価格・残高・配布数はサーバーが検証する。
            sessionStorage.setItem(storageKey, JSON.stringify(intent));
            const { data } = await axios.post<Order>('/api/shop/orders', intent, { loadingScope: scope });
            if (resumeFairy(data, userId)) {
                sessionStorage.removeItem(storageKey);
                showReceipt(null);
                return;
            }
            showReceipt(data.reference);
            setOrder(data);
            reload((v) => v + 1);
        } catch (cause) {
            const status = axios.isAxiosError(cause) ? cause.response?.status : undefined;
            const disabled = axios.isAxiosError(cause) && cause.response?.data?.errors?.payment;
            if (status === 422 || status === 409 || status === 401 || status === 403 || disabled) {
                sessionStorage.removeItem(storageKey);
                setRestored(undefined);
                showReceipt(null);
                setPage('shop');
                reload((v) => v + 1);
                setPurchaseError(
                    axios.isAxiosError(cause) ? cause.response?.data?.message : '購入できませんでした。',
                );
            } else {
                showReceipt(intent.reference);
                reload((v) => v + 1);
            }
        } finally {
            sending.current = false;
            setBusy(false);
        }
    }
    const title = reference
        ? '購入明細'
        : page === 'packs'
          ? 'コイン購入'
          : page === 'product'
            ? '商品購入'
            : page === 'history'
              ? historyTitle(kind)
              : page === 'fairy' ? '妖精の追加' : 'ショップ';
    function close() {
        if (!sending.current) onClose();
    }
    return (
        <dialog
            ref={dialog}
            className="world-shop"
            aria-label={title}
            onCancel={(e) => {
                e.preventDefault();
                close();
            }}
        >
            <PanelFrame title={title} loadingScope={scope} onClose={busy ? undefined : close}>
                <div className="shop-content" aria-busy={busy}>
                    {(page !== 'shop' || reference) && !(pending && !order && reference === pending.reference) && (
                        <button className="shop-link" onClick={back}>
                            ‹ ショップに戻る
                        </button>
                    )}
                    {error && (
                        <p role="alert">
                            {error}{' '}
                            <button className="shop-link" onClick={() => reload((v) => v + 1)}>
                                再読み込み
                            </button>
                        </p>
                    )}
                    {purchaseError && <p role="alert">{purchaseError}</p>}
                    {reference ? (
                        <>
                            {order && order.reference === reference && (
                                <Receipt order={order} refresh={() => reload((v) => v + 1)} />
                            )}
                            {missing && pending?.reference === reference && (
                                <button
                                    className="world-primary-button"
                                    disabled={busy}
                                    onClick={() => purchase(pending)}
                                >
                                    同じ注文で再試行
                                </button>
                            )}
                        </>
                    ) : (
                        catalog && (
                            <>
                                {page === 'shop' && (
                                    <div className="shop-wallet">
                                        <span>
                                            所持<span className="shop-coin-unit">コイン</span>　<b>{number(catalog.balance)}</b>
                                        </span>
                                        <button
                                            onClick={() => {
                                                setPack(null);
                                                setPage('packs');
                                            }}
                                        >
                                            ＋ コイン購入
                                        </button>
                                    </div>
                                )}
                                <div hidden={page !== 'shop'}>
                                    <ShopProducts
                                        products={catalog.products}
                                        fairyOffer={catalog.fairy_offer}
                                        onAddFairy={() => setPage('fairy')}
                                        onPick={(p) => {
                                            setProduct(p);
                                            setQty(1);
                                            setPage('product');
                                        }}
                                        onHistory={(k) => {
                                            setKind(k);
                                            setPage('history');
                                        }}
                                    />
                                </div>
                                {page === 'fairy' && fairyPrice !== null && (
                                    <>
                                        <p className="my-4"><CoinAmount amount={fairyPrice}/>で妖精を追加します。よろしいですか？</p>
                                        <div className="shop-actions">
                                            <button className="shop-link" disabled={busy} onClick={back}>キャンセル</button>
                                            <button className="world-primary-button" disabled={busy || catalog.balance < fairyPrice}
                                                onClick={() => purchase({
                                                    reference: orderReference(), kind: 'fairy', code: catalog.fairy_offer.code,
                                                    quantity: 1, unit_coins: fairyPrice,
                                                })}>
                                                はい
                                            </button>
                                        </div>
                                        {catalog.balance < fairyPrice && <p role="status">コインが足りません。</p>}
                                    </>
                                )}
                                {page === 'packs' && (
                                    <>
                                        <div className="shop-list" aria-label="コインプラン">
                                            {catalog.packs.map((p) => (
                                                <button
                                                    className="shop-row"
                                                    aria-pressed={p.code === pack?.code}
                                                    key={p.code}
                                                    onClick={() => setPack(p)}
                                                >
                                                    <span aria-hidden="true">
                                                        {p.code === pack?.code ? '◉' : '○'}
                                                    </span>
                                                    <span className="grow">
                                                        <b><CoinAmount amount={p.base_coins + p.bonus_coins}/></b>
                                                        <small>
                                                            基本 {number(p.base_coins)}
                                                            {p.bonus_coins > 0 &&
                                                                ' ＋ ' +
                                                                    number(p.bonus_coins) +
                                                                    '（' +
                                                                    p.bonus_percent +
                                                                    '%）'}
                                                        </small>
                                                    </span>
                                                    <strong>{yen(p.amount_jpy)}</strong>
                                                </button>
                                            ))}
                                        </div>
                                        <small>
                                            {catalog.mock_payments
                                                ? '模擬決済です。実際の請求は発生しません。'
                                                : '現在コインの購入を停止しています。'}
                                        </small>
                                        <div className="shop-actions">
                                            <span>お支払い金額　{pack ? yen(pack.amount_jpy) : '—'}</span>
                                            <button
                                                className="world-primary-button"
                                                disabled={busy || !pack || !catalog.mock_payments}
                                                onClick={() => {
                                                    if (pack)
                                                        purchase({
                                                            reference: orderReference(),
                                                            kind: 'topup',
                                                            code: pack.code,
                                                            quantity: 1,
                                                        });
                                                }}
                                            >
                                                お支払いへ進む
                                            </button>
                                        </div>
                                    </>
                                )}
                                {page === 'product' && product && (
                                    <>
                                        <div className="shop-row">
                                            <ItemThumbnail item={product} className="size-[52px]" />
                                            <div><b>{product.name}</b><small>所有：{number(product.owned_quantity)}個</small></div>
                                        </div>
                                        {product.description && <p>{product.description}</p>}
                                        {product.weapon && <WeaponDetails weapon={product.weapon} />}
                                        <div className="shop-actions">
                                            <label htmlFor={scope+'-quantity'}>数量</label>
                                            <div className="shop-quantity">
                                                <button type="button" aria-label="購入数を減らす" disabled={busy || qty <= 1}
                                                    onClick={() => setQty(q => q - 1)}>−</button>
                                                <input id={scope+'-quantity'} type="text" inputMode="numeric" pattern="[0-9]*"
                                                    disabled={busy} value={qty || ''} onChange={e => {
                                                        const value = e.target.value.normalize('NFKC');
                                                        if (/^\d*$/.test(value) && Number(value) <= 2147483647) setQty(Number(value));
                                                    }} onBlur={() => setQty(q => Math.max(1, q))}/>
                                                <button type="button" aria-label="購入数を増やす" disabled={busy || qty >= 2147483647}
                                                    onClick={() => setQty(q => q + 1)}>＋</button>
                                            </div>
                                        </div>
                                        <div className="shop-actions">
                                            合計 <CoinAmount amount={qty * product.price}/>
                                            <button
                                                className="world-primary-button"
                                                disabled={
                                                    busy ||
                                                    !Number.isInteger(qty) ||
                                                    qty < 1 ||
                                                    qty > 2147483647 ||
                                                    qty * product.price > catalog.balance
                                                }
                                                onClick={() =>
                                                    purchase({
                                                        reference: orderReference(),
                                                        kind: 'item',
                                                        code: product.code,
                                                        quantity: qty,
                                                        unit_coins: product.price,
                                                    })
                                                }
                                            >
                                                {qty * product.price > catalog.balance
                                                    ? 'コインが足りません'
                                                    : 'コインで購入する'}
                                            </button>
                                        </div>
                                    </>
                                )}
                                {page === 'history' && (
                                    <History kind={kind} loadingScope={scope} onPick={showReceipt} />
                                )}
                            </>
                        )
                    )}
                </div>
            </PanelFrame>
        </dialog>
    );
}
