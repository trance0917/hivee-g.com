import assert from 'node:assert/strict';
import {test} from 'node:test';
import {finishOrderReview, pendingIntent} from '../resources/js/pages/world/components/shop/shopTypes.ts';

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
