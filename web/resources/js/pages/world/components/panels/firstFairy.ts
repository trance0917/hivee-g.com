import { displayNameError } from '../../../../validation/displayName.ts';

export type FirstFairy = { specialty: number; name: string };

// 村を探している間は妖精を作成しない。同じタブで再読み込みした本人だけが選択を復元できる。
const draftKey = (owner: number) => 'hivee.first-fairy.' + owner;

export function firstFairyDraft(owner: number): FirstFairy | null {
    try {
        const draft = JSON.parse(sessionStorage.getItem(draftKey(owner)) ?? 'null');
        if (draft && (draft.specialty === 1 || draft.specialty === 2)
            && typeof draft.name === 'string' && draft.name && !displayNameError(draft.name)) {
            // 購入枠IDなど、フォームに存在しない値は復元しない。
            return { specialty: draft.specialty, name: draft.name };
        }
    } catch {
        // 保存が禁止された端末や、読み取れない旧形式では通常の選択から開始する。
    }
    return null;
}

export function rememberFirstFairy(owner: number, draft: FirstFairy | null) {
    try {
        if (draft) sessionStorage.setItem(draftKey(owner), JSON.stringify(draft));
        else sessionStorage.removeItem(draftKey(owner));
    } catch {
        // 保存不可でも、画面内の選択を使ってそのまま登録できる。
    }
}
