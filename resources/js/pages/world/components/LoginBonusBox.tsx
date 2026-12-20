import { useState } from 'react';
import { ItemThumbnail } from './ItemArtwork';
import type { ItemRarity } from './itemRarity';

export type Reward = { id: number; code: string; name: string; category: string; rarity: ItemRarity; quantity: number };

type Props = {
    items: Reward[];
    count: number;
    busy: boolean;
    submitting: boolean;
    onConfirm: (ids: number[]) => void;
};

// 候補1種類を1枠として扱う。1枠に入っている個数は管理画面の設定で決まる。
export default function LoginBonusBox({ items, count, busy, submitting, onConfirm }: Props) {
    const [chosen, setChosen] = useState<Reward[]>([]);
    const full = chosen.length === count;
    function add(item: Reward) {
        setChosen(current => current.length >= count || current.some(choice => choice.id === item.id)
            ? current : [...current, item]);
    }

    return <section aria-label="今日のログイン報酬" aria-busy={busy}>
        <p className="mb-2 text-sm text-stone-700">
            {items.length === 1 ? '今日の報酬を選んでください。'
                : <>{items.length}種類のうち <strong className="text-amber-900">{count}種類</strong> を選んでください。</>}
        </p>
        <div className={'grid gap-1.5 ' + (items.length > 1 ? 'grid-cols-2' : 'grid-cols-1')}>
            {items.map(item => {
                const selected = chosen.some(choice => choice.id === item.id);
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
            <div className="flex justify-center gap-2">
                {Array.from({ length: count }, (_, slot) => {
                    const item = chosen[slot];
                    return item ? <button type="button" key={item.id} disabled={busy}
                        aria-label={item.name + ' ×' + item.quantity + ' を箱から外す'}
                        title={item.name + 'を外す'} onClick={() => setChosen(current => current.filter(i => i.id !== item.id))}
                        className="relative grid size-14 place-items-center rounded-md border border-amber-800/30 bg-white hover:bg-orange-50">
                        <ItemThumbnail item={item} className="size-11"/>
                        <span className="absolute -top-1 -right-1 grid size-5 place-items-center rounded-full bg-[#795435] text-sm leading-none text-white">×</span>
                        <span className="absolute right-0 bottom-0 rounded-tl bg-white/90 px-0.5 text-[11px] leading-tight font-semibold tabular-nums">×{item.quantity.toLocaleString('ja-JP')}</span>
                    </button> : <span key={'empty-' + slot} aria-hidden="true"
                        className="grid size-14 place-items-center rounded-md border border-dashed border-[#bc995b] bg-white/50 text-lg text-[#ab8750]">◇</span>;
                })}
            </div>
            <p className="mt-2 text-center text-xs text-stone-600">箱の中のアイテムを押すと外せます。</p>
        </div>
        <button type="button" disabled={!full || busy} onClick={() => onConfirm(chosen.map(item => item.id))}
            className="mx-auto block min-h-11 w-full rounded-md border border-[#8a602b] bg-gradient-to-b from-[#b47b30] to-[#886027] px-3 py-2 font-bold text-white shadow-sm enabled:hover:brightness-110 disabled:cursor-not-allowed disabled:opacity-45 disabled:grayscale">
            {submitting ? '受け取り中…' : 'OK'}
        </button>
    </section>;
}
