import assert from 'node:assert/strict';
import {test} from 'node:test';
import {canRestoreCheckout, finishOrderReview, matchesCheckout, pendingIntent} from '../resources/js/pages/world/components/shop/shopTypes.ts';

test('Stripeからブラウザで戻るときは本人の未払い確認済みの注文だけをプランに戻す', () => {
    // 明細URL・通信断・入金待ち・完了済みの場合はプラン復元よりも明細の確認を優先する。
    const pending = {kind:'topup', reference:'a', checkoutOpened:true};
    const order = {kind:'topup', reference:'a', provider:'stripe', status:'pending', can_resume:true};
    assert.equal(canRestoreCheckout(null, pending, order), true);
    assert.equal(canRestoreCheckout('a', pending, order), false);
    assert.equal(canRestoreCheckout(null, null, order), false);
    assert.equal(canRestoreCheckout(null, {...pending, checkoutOpened:undefined}, order), false);
    for (const change of [{reference:'b'}, {kind:'item'}, {provider:'mock'}, {can_resume:undefined},
        {status:'completed'}, {status:'cancelled'}, {status:'failed'}]) {
        assert.equal(canRestoreCheckout(null, pending, {...order, ...change}), false);
    }
});

test('同じコインプランの再開だけに元の取引番号を使える', () => {
    // 同じプランコードで価格や特典が変わった場合も、新しい表示条件と古い注文を混ぜない。
    const pack = {code:'2000', amount_jpy:3200, base_coins:2000, bonus_coins:100, bonus_percent:5};
    const order = {...pack, product_code:pack.code};
    assert.equal(matchesCheckout(pack, null), false);
    assert.equal(matchesCheckout(pack, order), true);
    for (const field of Object.keys(pack)) {
        assert.equal(matchesCheckout({...pack, [field]:pack[field]+1}, order), false, field);
    }
});

test('見送りは該当の404だけを解除し、通信失敗や他人の保留注文には触れない', () => {
    // タブ内の注文復元を、実際の決済や通信を行わずに確かめる。
    const original = Object.getOwnPropertyDescriptor(globalThis, 'sessionStorage');
    const store = new Map();
    Object.defineProperty(globalThis, 'sessionStorage', {
        configurable:true, value:{getItem:key=>store.get(key), removeItem:key=>store.delete(key)},
    });
    try {
        const key = 'hivee.shop.pending.1';
        const other = 'hivee.shop.pending.2';
        const intent = {reference:'a', kind:'item', code:'bell', quantity:1, unit_coins:50};
        store.set(key, JSON.stringify(intent));
        store.set(other, JSON.stringify(intent));
        finishOrderReview(key, 'a', undefined, null);
        finishOrderReview(key, 'b', undefined, 'b');
        finishOrderReview(key, 'a', undefined, 'b');
        assert.deepEqual(pendingIntent(key), intent);
        finishOrderReview(key, 'a', undefined, 'a');
        assert.equal(pendingIntent(key), null);
        assert.deepEqual(pendingIntent(other), intent);
        finishOrderReview(other, 'a', 'a', null);
        assert.equal(pendingIntent(other), null);
    } finally {
        if (original) Object.defineProperty(globalThis, 'sessionStorage', original);
        else delete globalThis.sessionStorage;
    }
});
