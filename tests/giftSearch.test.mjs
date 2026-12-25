import assert from 'node:assert/strict';
import test from 'node:test';
import {giftSearch} from '../resources/js/settings/giftSearch.ts';

test('報酬の検索は仮名・全半角を揃え、複数の条件を品名・効果・コードから探す', () => {
    // 検索語は異なる欄にあってもよいが、すべて一致する品だけを返す。
    const parts = ['スズメの羽', 'レア', '攻撃回数＋１', 'wing_a', null];
    assert.equal(giftSearch('すずめ　攻撃 +1')(parts), true);
    assert.equal(giftSearch('ｽｽﾞﾒ れあ ＷＩＮＧ')(parts), true);
    assert.equal(giftSearch('すずめ +2')(parts), false);
    assert.equal(giftSearch(' ')(parts), true);
});
