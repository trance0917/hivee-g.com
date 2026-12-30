import DismissibleDialog from '@/components/DismissibleDialog';
import { SalesDisclosureLink } from '@/components/LegalLinks';
import axios from 'axios';
import { useInitialDataStore } from '@/stores/useInitialDataStore';
import { useEffect, useId, useRef, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import PanelFrame from '../panels/PanelFrame';
import { ShopProducts } from './ShopProducts';
import { availability, BundleContents } from './BundleDetails';
import { WeaponDetails } from '../WeaponDetails';
import { History, Receipt } from './ShopOrders';
import {
    yen,
    number,
    historyTitle,
    orderReference,
    pendingIntent,
    finishOrderReview,
    canRestoreCheckout,
    matchesCheckout,
    type Catalog,
    type Bundle,
    type Kind,
    type Order,
    type Pack,
    type Product,
    type PendingIntent,
} from './shopTypes';
import CoinAmount from './CoinAmount';
import BulkPrice from './BulkPrice';
import GachaDetails from './GachaDetails';
import type { Gacha } from './shopTypes';
import { ItemThumbnail } from '../ItemArtwork';
import './shop.css';

type Page = 'shop' | 'packs' | 'product' | 'bulk' | 'history' | 'fairy' | 'bundle' | 'gacha';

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
    const [selectedPack, setPack] = useState<Pack | null>(null);
    const [resumeOrder, setResumeOrder] = useState<Order | null>(null);
    const pack = selectedPack ?? (resumeOrder && catalog?.packs.find(p => matchesCheckout(p, resumeOrder)));
    const [product, setProduct] = useState<Product | null>(null);
    const [bundle, setBundle] = useState<Bundle | null>(null);
    const [gacha, setGacha] = useState<Gacha | null>(null);
    const [qty, setQty] = useState(1);
    const [kind, setKind] = useState<Kind>('topup');
    const [order, setOrder] = useState<Order | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [purchaseError, setPurchaseError] = useState('');
    const [version, reload] = useState(0);
    // 404を受けた取引番号だけを見送り可能にする。タイムアウトは注文結果が不明なまま。
    const [missing, setMissing] = useState<string | null>(null);
    const pending = pendingIntent(storageKey);
    // 送信前から残っていた注文だけを復元する。進行中のPOSTを先回りしてGETしない。
    const [restored, setRestored] = useState(() => pendingIntent(storageKey)?.reference);
    const reference = ref || restored;
    const fairyPrice = catalog?.fairy_offer.price ?? null;
    const bulk = page === 'bulk' ? product?.bulk_offer : null;
    const itemCount = qty * (bulk?.size ?? 1);
    const maxQty = Math.floor(2147483647 / (bulk?.size ?? 1));
    const totalPrice = qty * (bulk?.price ?? product?.price ?? 0);

    useEffect(() => {
        const d = dialog.current;
        d?.showModal();
        return () => d?.close();
    }, []);
    useEffect(() => {
        // ブラウザの「戻る」で画面ごと復元されると初期化が走らない。再読み込み時と同じ本人の注文照合を通す。
        function onPageShow(event: PageTransitionEvent) {
            if (!event.persisted) return;
            const previous = pendingIntent(storageKey);
            if (!previous?.checkoutOpened) return;
            if (!ref) setRestored(previous.reference);
            else if (ref === previous.reference) reload(v => v + 1);
        }
        window.addEventListener('pageshow', onPageShow);
        return () => window.removeEventListener('pageshow', onPageShow);
    }, [storageKey, ref]);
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
        setMissing(null);
        setOrder(null);
        // 戻りURLや再読み込みはGETで明細を読み、未確定のStripe注文だけを照合する。
        // 自動確認から購入APIを呼ばず、新しい決済を開始しない。
        let timer: number | undefined;
        if (reference) {
            const url = '/api/shop/orders/' + encodeURIComponent(reference);
            const options = { signal: controller.signal, loadingScope: false as const };
            let found = false;
            const readReceipt = async (attempt = 0) => {
                try {
                    let { data } = await axios.get<Order>(url, options);
                    if (controller.signal.aborted) return;
                    found = true;
                    if (data.kind === 'topup' && data.provider === 'stripe' && data.status === 'pending') {
                        // 通知より先に戻ったときは初回だけStripeを照合。処理中なら以降は自分の明細だけを読む。
                        if (attempt === 0) {
                            try {
                                data = (await axios.post<Order>(url + '/verify', {}, options)).data;
                            } catch (cause) {
                                // 外部照会の一時的な障害中も、通知による確定を待てるようにする。
                                if (!axios.isAxiosError(cause) || (cause.response && cause.response.status !== 503 && cause.response.status !== 429)) throw cause;
                            }
                        }
                        if (controller.signal.aborted) return;
                        const delay = [1000, 2000, 4000, 8000][attempt];
                        if (data.status === 'pending' && !data.can_resume && delay) {
                            timer = window.setTimeout(() => void readReceipt(attempt + 1), delay);
                            return;
                        }
                    }
                    if (!controller.signal.aborted) {
                        // 未払いを確認できたときだけ保留を解除する。再開は次に「お支払いへ進む」を押した時点。
                        if (canRestoreCheckout(ref, pendingIntent(storageKey), data)) {
                            finishOrderReview(storageKey, reference, data.reference, null);
                            setResumeOrder(data);
                            setPack(null);
                            setCatalog(null);
                            setPage('packs');
                            setRestored(undefined);
                            return;
                        }
                        setOrder(data);
                        if (resumeFairy(data, userId)) {
                            if (data.reference === pendingIntent(storageKey)?.reference) sessionStorage.removeItem(storageKey);
                            showReceipt(null);
                            return;
                        }
                        if (data.reference === pendingIntent(storageKey)?.reference && ref === data.reference)
                            sessionStorage.removeItem(storageKey);
                    }
                } catch (cause) {
                    if (!controller.signal.aborted) {
                        // 照合だけが失敗した既存の注文に、新規注文の再試行ボタンを出さない。
                        const missingOrder = !found && axios.isAxiosError(cause) && cause.response?.status === 404;
                        setMissing(missingOrder ? reference : null);
                        setError(
                            missingOrder
                                ? '注文を確認できませんでした。'
                                : '取引の状態を取得できませんでした。',
                        );
                    }
                }
            };
            void readReceipt();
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
        return () => {
            controller.abort();
            window.clearTimeout(timer);
        };
    }, [reference, ref, userId, storageKey, scope, version]);

    function back() {
        if (sending.current) return;
        if (reference) {
            finishOrderReview(storageKey, reference, order?.reference, missing);
            showReceipt(null);
        }
        setMissing(null);
        setRestored(undefined);
        setResumeOrder(null);
        setOrder(null);
        setError('');
        setPurchaseError('');
        setPage('shop');
    }
    async function purchase({ checkoutOpened: _opened, ...intent }: PendingIntent) {
        if (sending.current) return;
        const unresolved = pendingIntent(storageKey);
        if (unresolved && unresolved.reference !== intent.reference) {
            showReceipt(unresolved.reference);
            return;
        }
        sending.current = true;
        setMissing(null);
        setBusy(true);
        setError('');
        setPurchaseError('');
        try {
            // タブ内の復元用フラグは再送せず、決済先が返るまでは通信未確認の注文として扱う。
            // 応答が途切れても同じ取引番号で再開する。価格・残高・配布数はサーバーが検証する。
            sessionStorage.setItem(storageKey, JSON.stringify(intent));
            const { data } = await axios.post<Order>('/api/shop/orders', intent, { loadingScope: scope });
            // 同一タブに取引番号を残し、履歴に戻っても自動で再決済しない。
            if (data.checkout_url?.startsWith('https://checkout.stripe.com/')) {
                sessionStorage.setItem(storageKey, JSON.stringify({ ...intent, checkoutOpened: true }));
                window.location.assign(data.checkout_url);
                return;
            }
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
                setResumeOrder(null);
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
        ? (order?.kind === 'gacha' ? 'ガチャ結果' : '購入明細')
        : page === 'gacha' ? '有料ガチャ'
        : page === 'packs'
          ? 'コイン購入'
          : page === 'product' || page === 'bulk' || page === 'bundle'
            ? '商品購入'
            : page === 'history'
              ? historyTitle(kind)
              : page === 'fairy' ? '妖精の追加' : 'ショップ';
    function close() {
        if (!sending.current) onClose();
    }
    return (
        <DismissibleDialog
            ref={dialog}
            className="world-shop"
            aria-label={title}
            onCancel={(e) => {
                e.preventDefault();
                close();
            }}
        >
            <PanelFrame scrollBody title={title} loadingScope={scope} onClose={busy ? undefined : close}>
                <div className="shop-content" aria-busy={busy}>
                    {(page !== 'shop' || reference) && (
                        <button className="shop-link" disabled={busy} onClick={back}>
                            {reference && missing === reference && pending?.reference === reference
                                ? '‹ 再試行せずショップに戻る' : '‹ ショップに戻る'}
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
                            {!error && order?.reference !== reference && <p role="status" className="py-4">購入明細を確認しています…</p>}
                            {order && order.reference === reference && (
                                <Receipt order={order} refresh={() => reload((v) => v + 1)} />
                            )}
                            {order?.reference === reference && order.status === 'pending' && order.provider === 'stripe' && order.can_resume && (
                                <button className="shop-link" disabled={busy} onClick={() => purchase({
                                    reference: order.reference, code: order.product_code, kind: 'topup', quantity: 1,
                                    amount_jpy: order.amount_jpy, bonus_coins: order.bonus_coins,
                                })}>同じ注文で支払いを再開</button>
                            )}
                            {missing === reference && pending?.reference === reference && (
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
                                {page === 'shop' && pending && (
                                    <p role="status">
                                        結果を確認できていない注文があります。次の購入前に
                                        <button className="shop-link" onClick={() => showReceipt(pending.reference)}>
                                            注文を確認する
                                        </button>
                                    </p>
                                )}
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
                                {/* 移行前の購入分しかない人にも期限の有無を伝える。 */}
                                {page === 'shop' && (!!catalog.lots?.length || catalog.legacy_paid > 0) && (
                                    <details className="mt-2 text-sm">
                                        <summary className="cursor-pointer py-1">コインの有効期限（日本時間）</summary>
                                        <ul className="max-h-36 overflow-y-auto">
                                            {catalog.lots.map((lot, index) => <li key={index}>
                                                {lot.expires_at} に失効　{number(lot.remaining)} コイン
                                            </li>)}
                                        </ul>
                                        {catalog.legacy_paid > 0 && <small>移行前の残高　{number(catalog.legacy_paid)} コイン（期限なし）</small>}
                                    </details>
                                )}
                                <div hidden={page !== 'shop'}>
                                    <ShopProducts
                                        products={catalog.products}
                                        bundles={catalog.bundles}
                                        gachas={catalog.gachas}
                                        onGacha={g => {setGacha(g); setPage('gacha');}}
                                        onBundle={b => {setBundle(b); setPage('bundle');}}
                                        fairyOffer={catalog.fairy_offer}
                                        onAddFairy={() => setPage('fairy')}
                                        onPick={(p, isBulk) => {
                                            setProduct(p);
                                            setQty(1);
                                            setPage(isBulk ? 'bulk' : 'product');
                                        }}
                                        onHistory={(k) => {
                                            setKind(k);
                                            setPage('history');
                                        }}
                                    />
                                </div>
                                {page === 'gacha' && gacha && <GachaDetails key={gacha.code} offer={gacha} balance={catalog.paid_balance} busy={busy}
                                    draw={quantity => purchase({ reference: orderReference(), kind: 'gacha', code: gacha.code,
                                        quantity, unit_coins: gacha.price, quote: gacha.quote })}/>}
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
                                                            {p.bonus_coins > 0 && <span className="font-bold text-green-700"> ＋ {number(p.bonus_coins)}（{p.bonus_percent}%）</span>}
                                                        </small>
                                                    </span>
                                                    <strong>{yen(p.amount_jpy)}</strong>
                                                </button>
                                            ))}
                                        </div>
                                        <small className="mt-2">
                                            {catalog.stripe_payments
                                                ? 'カードで都度払い。支払い確認後すぐに付与します。購入者都合での返金は原則できません。'
                                                : catalog.mock_payments
                                                ? '模擬決済です。実際の請求は発生しません。'
                                                : '現在コインの購入を停止しています。'}
                                        </small>
                                        <small>ボーナスを含め付与から1年間有効。追加購入で期限は延長されません。</small>
                                        {/* 決済に進む直前に、選択中の総数と価格を確認してプランを選び直せる。 */}
                                        <div className="legal-links flex min-h-9 justify-center">
                                            <SalesDisclosureLink />
                                        </div>
                                        <div className="shop-actions">
                                            <div className="shop-payment" aria-live="polite">
                                                {pack && <small>受取合計　{number(pack.base_coins + pack.bonus_coins)} コイン</small>}
                                                <div>合計（税込） <strong>{pack ? yen(pack.amount_jpy) : '—'}</strong></div>
                                            </div>
                                            <button
                                                className="world-primary-button"
                                                disabled={busy || !pack || !(catalog.mock_payments || catalog.stripe_payments)}
                                                onClick={() => {
                                                    if (pack)
                                                        purchase({
                                                            reference: resumeOrder && matchesCheckout(pack, resumeOrder)
                                                                ? resumeOrder.reference : orderReference(),
                                                            kind: 'topup',
                                                            code: pack.code,
                                                            amount_jpy: pack.amount_jpy, bonus_coins: pack.bonus_coins,
                                                            quantity: 1,
                                                        });
                                                }}
                                            >
                                                お支払いへ進む
                                            </button>
                                        </div>
                                    </>
                                )}
                                {page === 'bundle' && bundle && <>
                                    <div className="shop-row"><img className="size-16 object-contain" src={bundle.image} alt=""/>
                                        <span><b>{bundle.name}</b><small>{availability(bundle)}</small></span></div>
                                    {bundle.note && <p>{bundle.note}</p>}
                                    {bundle.ends_on && <small>販売終了　{bundle.ends_on}（日本時間）</small>}
                                    <BundleContents items={bundle.contents}/>
                                    <div className="shop-actions">
                                        <span>合計 <CoinAmount amount={bundle.price}/></span>
                                        <button className="world-primary-button" disabled={busy || bundle.remaining === 0 || catalog.balance < bundle.price}
                                            onClick={() => purchase({reference:orderReference(), kind:'bundle', code:bundle.code,
                                                unit_coins:bundle.price, quantity:1, quote:bundle.quote})}>
                                            {bundle.remaining === 0 ? '購入上限に達しました' : catalog.balance < bundle.price ? 'コインが足りません' : 'セットを購入する'}
                                        </button>
                                    </div>
                                </>}
                                {(page === 'product' || page === 'bulk') && product && (
                                    <>
                                        <div className="shop-row">
                                            <ItemThumbnail item={product} className="size-[52px]" />
                                            <div><b>{product.name}{bulk && '×' + bulk.size}</b><small>所有：{number(product.owned_quantity)}個</small></div>
                                        </div>
                                        {product.description && <p className="mt-3">{product.description}</p>}
                                        {product.weapon && <WeaponDetails weapon={product.weapon} />}
                                        <div className="shop-actions">
                                            <label htmlFor={scope+'-quantity'}>{bulk ? 'セット数' : '数量'}</label>
                                            <div className="shop-quantity">
                                                <button type="button" aria-label="購入数を減らす" disabled={busy || qty <= 1}
                                                    onClick={() => setQty(q => q - 1)}>−</button>
                                                <input id={scope+'-quantity'} type="text" inputMode="numeric" pattern="[0-9]*"
                                                    disabled={busy} value={qty || ''} onChange={e => {
                                                        const value = e.target.value.normalize('NFKC');
                                                        if (/^\d*$/.test(value) && Number(value) <= maxQty) setQty(Number(value));
                                                    }} onBlur={() => setQty(q => Math.max(1, q))}/>
                                                <button type="button" aria-label="購入数を増やす" disabled={busy || qty >= maxQty}
                                                    onClick={() => setQty(q => q + 1)}>＋</button>
                                            </div>
                                            {bulk && <span>受取 {number(itemCount)}個</span>}
                                        </div>
                                        <div className="shop-actions">
                                            合計 {bulk ? <BulkPrice regular={bulk.regular_price} discounted={bulk.price} count={qty}/> : <CoinAmount amount={totalPrice}/>}
                                            <button
                                                className="world-primary-button"
                                                disabled={
                                                    busy ||
                                                    !Number.isInteger(qty) ||
                                                    qty < 1 ||
                                                    qty > maxQty ||
                                                    totalPrice > catalog.balance
                                                }
                                                onClick={() =>
                                                    purchase({
                                                        reference: orderReference(),
                                                        kind: bulk ? 'bulk' : 'item',
                                                        code: product.code,
                                                        quantity: itemCount,
                                                        unit_coins: product.price,
                                                    })
                                                }
                                            >
                                                {totalPrice > catalog.balance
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
                    {/* 商品確認・明細・エラーでも問い合わせ先に戻れるようにする。 */}
                </div>
            </PanelFrame>
        </DismissibleDialog>
    );
}
