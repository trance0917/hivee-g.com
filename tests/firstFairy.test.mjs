import assert from 'node:assert/strict';
import test from 'node:test';
import { firstFairyDraft, rememberFirstFairy } from '../resources/js/pages/world/components/panels/firstFairy.ts';

// 実行環境によってはsessionStorage自体が読み取り専用のため、元の定義ごと保存して戻す。
function setTestStorage(t, descriptor) {
    const previous = Object.getOwnPropertyDescriptor(globalThis, 'sessionStorage');
    Object.defineProperty(globalThis, 'sessionStorage', { configurable: true, ...descriptor });
    t.after(() => {
        if (previous) Object.defineProperty(globalThis, 'sessionStorage', previous);
        else delete globalThis.sessionStorage;
    });
}

test('村を探す妖精の下書きはアカウント別に扱い、作成後に削除できる', t => {
    // ストレージからは系統と名前だけを復元し、購入枠の指定や不正な入力を引き継がない。
    const entries = new Map();
    setTestStorage(t, { value: {
        setItem: (k, v) => entries.set(k, v),
        getItem: k => entries.get(k) ?? null,
        removeItem: k => entries.delete(k),
    } });
    const draft = { name: 'こはる', specialty: 2 };
    rememberFirstFairy(17, {...draft, character_id: 8});
    assert.deepEqual(firstFairyDraft(17), draft);
    assert.equal(firstFairyDraft(21), null);
    rememberFirstFairy(17, null);
    assert.equal(firstFairyDraft(17), null);
    assert.equal(entries.size, 0);
    for (const invalid of [{...draft, specialty: 3}, {...draft, name: '８８'}, {...draft, name: ''}]) {
        rememberFirstFairy(17, invalid);
        assert.equal(firstFairyDraft(17), null);
    }
});

test('ストレージが使えない端末でも初回選択が例外で止まらない', t => {
    // Node.jsにsessionStorageが実装された環境でも読み書きに失敗する状況を再現する。
    setTestStorage(t, { get() { throw new Error('blocked'); } });
    assert.equal(firstFairyDraft(17), null);
    assert.doesNotThrow(() => rememberFirstFairy(17, { name: 'こはる', specialty: 1 }));
});
