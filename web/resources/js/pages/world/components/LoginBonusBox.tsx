import { useState } from 'react';
import { ItemThumbnail } from './ItemArtwork';
import type { ItemRarity } from './itemRarity';

export type Reward = {
    id: number; code: string; name: string; category: string; rarity: ItemRarity; quantity: number;
    // 未受取の当日候補だけが効果と説明を持つ。過去の明細・カレンダーにも同じ型を使う。
    effects?: string[]; description?: string | null;
};

type Props = {
    items: Reward[];
    count: number;
    busy: boolean;
    submitting: boolean;
    onConfirm: (ids: number[]) => void;
};

// 候補1種類を1枠として扱う。1枠に入っている個数は管理画面の設定で決まる。
export default function LoginBonusBox({ items, count, busy, submitting, onConfirm }: Props) {
    // 同じ候補を再照会したときも、説明は最新のものを選択順で表示する。
    const [chosenIds, setChosenIds] = useState<number[]>([]);
    const chosen = chosenIds.map(id => items.find(item => item.id === id)).filter(item => item !== undefined);
    const full = chosen.length === count;
    function add(item: Reward) {
        setChosenIds(current => current.length >= count || current.includes(item.id)
            ? current : [...current, item.id]);
    }

    return <section aria-label="今日のログイン報酬" aria-busy={busy}>
        <p className="mb-2 text-sm text-stone-700">
            {items.length === 1 ? '今日の報酬を選んでください。'
                : <>{items.length}種類のうち <strong className="text-amber-900">{count}種類</strong> を選んでください。</>}
        </p>
        <div className={'grid gap-1.5 ' + (items.length > 1 ? 'grid-cols-2' : 'grid-cols-1')}>
            {items.map(item => {
                const selected = chosenIds.includes(item.id);
                return <button type="button" key={item.id} aria-pressed={selected} disabled={busy || selected || full}
                    onClick={() => add(item)}
                    className={'relative flex min-w-0 items-center gap-1.5 rounded-md border p-1.5 text-left text-xs ' +
                        (selected ? 'border-amber-700/60 bg-amber-100/75 text-amber-950'
                            : 'border-amber-800/25 bg-white/70 enabled:hover:bg-amber-50 disabled:opacity-55')}>
                    <ItemThumbnail item={item} className="size-9 sm:size-10"/>
                    <span className="min-w-0 break-words">{item.name}
                        <span className="block font-semibold tabular-nums text-amber-900">×{item.quantity.toLocaleString('ja-JP')}</span>
                    </span>
                    {selected && <span aria-hidden="true" className="absolute -top-1 -left-1 grid size-4 place-items-center rounded-full bg-[#70502d] text-white">✓</span>}
                </button>;
            })}
        </div>
        <div className="my-3 rounded-lg border border-[#d9bb83] bg-gradient-to-b from-[#fffaf0] to-[#f9edcf] px-2 py-2 text-amber-950">
            <div className="mb-2 flex items-baseline justify-between">
                <h4 className="text-sm font-semibold">受け取り箱</h4>
                <span className="text-xs tabular-nums" role="status">{chosen.length} / {count} 種類</span>
            </div>
            {/* アイコンだけを取り外しボタンにし、説明はスクロール時に触れても選択を外さない。 */}
            <div aria-live="polite" className="divide-y divide-amber-800/15">
                {chosen.map(item => <div key={item.id} className="flex items-start gap-3 py-2 first:pt-0 last:pb-0">
                    <button type="button" disabled={busy}
                        aria-label={item.name + ' ×' + item.quantity + ' を箱から外す'}
                        title={item.name + 'を外す'} onClick={() => setChosenIds(current => current.filter(id => id !== item.id))}
                        className="relative grid size-12 shrink-0 place-items-center rounded-md border border-amber-800/30 bg-white hover:bg-orange-50">
                        <ItemThumbnail item={item} className="size-10"/>
                        <span className="absolute -top-1 -right-1 grid size-5 place-items-center rounded-full bg-[#795435] text-sm leading-none text-white">×</span>
                    </button>
                    <div className="min-w-0 flex-1 break-words text-sm leading-snug">
                        <p className="font-semibold">{item.name} <span className="whitespace-nowrap text-amber-900">×{item.quantity.toLocaleString('ja-JP')}</span>
                            {item.quantity > 1 && !!item.effects?.length && <span className="ml-2 inline-block text-xs font-normal text-stone-600">効果は1個あたり</span>}
                        </p>
                        {item.effects?.length ? item.effects.map((effect, index) =>
                            <p key={index} className={index ? 'mt-0.5 text-xs text-stone-600' : 'mt-0.5 text-stone-800'}>{effect}</p>
                        ) : <p className="mt-0.5 text-stone-700">{item.description?.trim() || 'このアイテムの説明はありません。'}</p>}
                    </div>
                </div>)}
            </div>
            {!full && <div className={'flex justify-center gap-2' + (chosen.length ? ' mt-2' : '')}>
                {Array.from({ length: count - chosen.length }, (_, slot) => <span key={slot} aria-hidden="true"
                    className="grid size-12 place-items-center rounded-md border border-dashed border-[#bc995b] bg-white/50 text-lg text-[#ab8750]">◇</span>)}
            </div>}
            <p className="mt-2 text-center text-xs text-stone-600">{chosen.length
                ? '箱の中のアイコンを押すと外せます。' : 'アイテムを選ぶと、ここに効果が表示されます。'}</p>
        </div>
        <button type="button" disabled={!full || busy} onClick={() => onConfirm(chosen.map(item => item.id))}
            className="mx-auto block min-h-11 w-full rounded-md border border-[#8a602b] bg-gradient-to-b from-[#b47b30] to-[#886027] px-3 py-2 font-bold text-white shadow-sm enabled:hover:brightness-110 disabled:cursor-not-allowed disabled:opacity-45 disabled:grayscale">
            {submitting ? '受け取り中…' : 'OK'}
        </button>
    </section>;
}
