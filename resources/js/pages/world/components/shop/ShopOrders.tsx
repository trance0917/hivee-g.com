import { useEffect, useState } from 'react';
import axios from 'axios';
import type { ReactNode } from 'react';
import CoinAmount from './CoinAmount';
import BulkPrice from './BulkPrice';
import { ItemThumbnail } from '../ItemArtwork';
import { BundleContents } from './BundleDetails';
import { number, yen, jst, historyTitle, type Kind, type Order } from './shopTypes';

export function History({
    kind,
    loadingScope,
    onPick,
}: {
    kind: Kind;
    loadingScope: string;
    onPick: (id: string) => void;
}) {
    const [page, setPage] = useState(1);
    const [revision, retry] = useState(0);
    const [result, setResult] = useState<{ data: Order[]; next_page_url: string | null } | null>(null);
    const [failed, setFailed] = useState(false);
    useEffect(() => {
        const controller = new AbortController();
        setFailed(false);
        setResult(null);
        axios
            .get('/api/shop/orders', { params: { kind, page }, loadingScope, signal: controller.signal })
            .then(({ data }) => {
                if (!controller.signal.aborted) setResult(data);
            })
            .catch(() => {
                if (!controller.signal.aborted) setFailed(true);
            });
        return () => controller.abort();
    }, [kind, page, revision, loadingScope]);
    if (failed) return <button onClick={() => retry((n) => n + 1)}>履歴を再読み込み</button>;
    if (!result) return null;
    return (
        <>
            <div className="shop-list" aria-label={historyTitle(kind)}>
                {result.data.map((o) => (
                    <button key={o.reference} className="shop-row" onClick={() => onPick(o.reference)}>
                        <span className="grow">
                            <b>
                                {o.product_name}
                                {o.kind === 'item' && ' × ' + o.quantity}
                                {o.kind === 'bulk' && '（受取' + number(o.quantity) + '個）'}
                                {o.kind === 'gacha' && '（' + number(o.quantity) + '回）'}
                            </b>
                            <small>{jst(o.created_at)}（日本時間）</small>
                        </span>
                        <span>
                            {o.entry
                                ? <>{o.entry.delta > 0 ? '＋' : '−'}<CoinAmount amount={Math.abs(o.entry.delta)}/></>
                                : '明細を確認'}
                        </span>{' '}
                        ›
                    </button>
                ))}
                {!result.data.length && <p className="py-6">まだ履歴がありません。</p>}
            </div>
            {(page > 1 || result.next_page_url) && (
                <div className="shop-actions">
                    <button disabled={page === 1} onClick={() => setPage((n) => n - 1)}>
                        前へ
                    </button>
                    <span>{page} ページ</span>
                    <button disabled={!result.next_page_url} onClick={() => setPage((n) => n + 1)}>
                        次へ
                    </button>
                </div>
            )}
        </>
    );
}

export function Receipt({ order: o, refresh }: { order: Order; refresh: () => void }) {
    if (o.status !== 'completed' || !o.entry) {
        const pending = o.status === 'pending' || o.status === 'completed';
        return (
            <div role="status">
                <p>
                    {/* 通知待ちの注文と、支払わずに戻った注文を区別する。 */}
                    {pending
                        ? o.can_resume ? 'お支払いはまだ完了していません。' : 'お支払いを確認中です。'
                        : o.status === 'cancelled'
                          ? 'お支払いはキャンセルされました。'
                          : 'お支払いが完了しませんでした。'}
                </p>
                <small>取引番号 {o.reference}</small>
                {pending && (
                    <button className="shop-link" onClick={refresh}>
                        決済状況を再確認
                    </button>
                )}
            </div>
        );
    }
    const e = o.entry;
    const fields: [string, ReactNode][] =
        o.kind === 'topup'
            ? [
                  ['お支払い金額', yen(o.amount_jpy)],
                  ['基本コイン', <CoinAmount amount={o.base_coins}/>],
                  ['ボーナス', <><CoinAmount amount={o.bonus_coins}/>（{o.bonus_percent}%）</>],
                  ['受取合計', <CoinAmount amount={e.delta}/>],
                  ['決済方法', o.provider === 'mock' ? '模擬決済' : 'Stripe'],
              ]
            // 自動失効は商品購入や有料ガチャの使用数に含めない。
            : o.kind === 'expiry' ? [['失効したコイン', <CoinAmount amount={-e.delta}/>]]
            : o.kind === 'gacha' ? [
                  ['ガチャ', o.product_name], ['抽選回数', number(o.quantity) + '回'],
                  ['使用した有料コイン', <CoinAmount amount={-e.delta}/>],
              ] : o.kind === 'bulk' ? [
                  ['購入商品', o.product_name],
                  ['受取数量', number(o.quantity) + '個'],
                  ['購入金額', <BulkPrice regular={o.unit_coins * o.quantity} discounted={-e.delta}/>],
              ] : [
                  ['購入商品', o.product_name],
                  ['単価 × 数量', <><CoinAmount amount={o.unit_coins}/> × {o.quantity}</>],
                  ['使用コイン', <CoinAmount amount={-e.delta}/>],
              ];
    fields.push(
        ['取引前 → 取引後の残高', <>{number(e.balance_after - e.delta)} → <span className={e.delta > 0 ? 'text-[calc(1em+2px)] text-red-700' : undefined}><CoinAmount amount={e.balance_after}/></span></>],
        ['確定日時（日本時間）', jst(o.completed_at ?? o.created_at)],
        ['取引番号', o.reference],
    );
    return (
        <>
            <p className="shop-success">{o.kind === 'expiry' ? 'コインの有効期限が切れました' : o.kind === 'fairy' ? '妖精の追加が完了しました' : o.kind === 'topup' ? '決済が完了しました' : '商品を倉庫に届けました'}</p>
            {o.gacha_details && <ol className="my-3 grid grid-cols-2 gap-2 sm:grid-cols-3" aria-label="抽選結果">
                {o.gacha_details.wins.map((id, i) => {
                    const prize = o.gacha_details!.prizes.find(p => p.id === id)!;
                    return <li key={i} className="flex items-center gap-2 rounded border border-amber-800/20 p-2">
                        <ItemThumbnail item={prize} className="size-10"/>{prize.name}
                    </li>;
                })}
            </ol>}
            <dl className="shop-receipt">
                {fields.map(([k, v]) => (
                    <div key={k}>
                        <dt>{k}</dt>
                        <dd>{v}</dd>
                    </div>
                ))}
            </dl>
            {o.bundle_details && <><BundleContents items={o.bundle_details.contents}/>
                {o.bundle_details.note && <small>{o.bundle_details.note}</small>}</>}
        </>
    );
}
