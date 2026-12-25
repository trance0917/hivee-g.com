import { useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import { itemArtworkSrc } from '../ItemArtwork';
import { rarities } from '../itemRarity';
import '../itemRarity.css';

export type HarvestItem = {
    code?: string;
    name?: string;
    category_code?: string;
    unit_weight?: number;
    source: 'terrain' | 'village';
    // 村の限定枠はどちらかの方式だけに在庫が残ることがある。
    harvest_method?: 'fairy' | 'gps' | 'both';
    specialty: 1 | 2 | null;
    rarity: keyof typeof rarities;
};

function slotKey(item: HarvestItem) {
    // 同じ品目でも、通常収穫と村限定、または異なる特別枠に同時に配置できる。
    return [item.source, item.rarity, item.specialty, item.code].join(':');
}

export function slotLabel(item: HarvestItem) {
    const group = item.source === 'village' ? '村独自アイテム' : item.specialty === null ? '共通' : item.specialty === 1 ? '狩猟' : '採集';
    const method = item.harvest_method && { fairy: '妖精のみ', gps: '現地のみ', both: '妖精・現地' }[item.harvest_method];
    return group + '・' + rarities[item.rarity].label + (method ? '（' + method + '）' : '');
}

export function ItemImage({ item }: { item: HarvestItem }) {
    const [missing, setMissing] = useState('');
    if (!item.code || !item.category_code) return <svg viewBox="0 0 40 40" aria-hidden="true" className="size-full text-stone-500">
        <text x="20" y="29" textAnchor="middle" fontSize="26" fill="currentColor">?</text></svg>;
    // 倉庫と同じ版の画像を参照し、差し替え前の道具の絵を残さない。
    const src = itemArtworkSrc(item.category_code, item.code);
    // 未制作の画像でも枠と操作を残す。実画像は品目コードのファイルを配置すれば表示される。
    if (missing === src) return item.source === 'village'
        ? <img src="/assets/images/items/shared/village-unique.svg" alt="" className="size-full object-contain" />
        : <span aria-hidden="true" className="text-base text-stone-500">◇</span>;
    return <img src={src} alt="" onError={() => setMissing(src)} className="size-full object-contain" />;
}

export default function VillageHarvestItems({ items }: { items: HarvestItem[] }) {
    const [openSlot, setOpenSlot] = useState<string | null>(null);
    const list = useRef<HTMLUListElement>(null);
    const activeButton = useRef<HTMLButtonElement>(null);
    const bubble = useRef<HTMLDivElement>(null);
    const bubbleId = useId();
    const selected = items.find(item => slotKey(item) === openSlot);

    useLayoutEffect(() => {
        const button = activeButton.current;
        const tip = bubble.current;
        const row = list.current;
        if (!button || !tip || !row) return;

        // 折り返した段でも押したアイコンを指す。吹き出しはスクロール枠の外に置き、端で切れないようにする。
        const position = () => {
            const bounds = row.getBoundingClientRect();
            const anchor = button.getBoundingClientRect();
            const center = anchor.left - bounds.left + anchor.width / 2;
            const left = Math.max(0, Math.min(center - tip.offsetWidth / 2, bounds.width - tip.offsetWidth));
            tip.style.left = left + 'px';
            tip.style.top = (anchor.top - bounds.top - 7) + 'px';
            tip.style.setProperty('--arrow-x', (center - left) + 'px');
        };
        position();
        const observer = new ResizeObserver(position);
        observer.observe(row);
        observer.observe(tip);
        return () => observer.disconnect();
    }, [selected]);

    // タッチ操作でも欄外を押せば閉じる。地図のクリックやドラッグはそのまま通す。
    useEffect(() => {
        if (openSlot === null) return;
        function dismissOutside(event: PointerEvent) {
            if (event.target instanceof Node && !list.current?.contains(event.target)) setOpenSlot(null);
        }
        document.addEventListener('pointerdown', dismissOutside, true);
        return () => document.removeEventListener('pointerdown', dismissOutside, true);
    }, [openSlot]);

    return (
        <section aria-label="収穫できるアイテム" className="mt-2 border-t border-amber-800/15 pt-2">
            <h3 className="mb-1 text-sm font-semibold">収穫できるアイテム</h3>
            <div className="relative">
                {items.length === 0 ? <p className="text-xs text-stone-600">収穫品の登録はありません。</p> :
                <ul ref={list} onScroll={() => setOpenSlot(null)}
                    className="flex max-h-[min(30dvh,14rem)] flex-wrap gap-1 overflow-y-auto p-0.5">
                    {items.map(item => {
                        const rarity = rarities[item.rarity];
                        const slot = slotKey(item);
                        const open = openSlot === slot;
                        return (
                            <li key={slot}>
                                <button type="button" ref={open ? activeButton : undefined} data-rarity={item.rarity}
                                    aria-label={(item.name ?? '？？？') + '、' + slotLabel(item)}
                                    aria-expanded={open} aria-controls={open ? bubbleId : undefined}
                                    onClick={() => setOpenSlot(open ? null : slot)} onBlur={() => setOpenSlot(null)}
                                    onKeyDown={event => { if (event.key === 'Escape') setOpenSlot(null); }}
                                    className={`item-rarity-frame relative grid size-[40px] place-items-center rounded border p-0.5 shadow-sm hover:brightness-105 focus-visible:outline-2 focus-visible:outline-amber-800 aria-expanded:ring-2 aria-expanded:ring-amber-700 ${rarity.frame}`}>
                                    <ItemImage key={item.category_code + '/' + item.code} item={item} />
                                    {item.source === 'village' && <span aria-hidden="true" className="village-unique-badge">★</span>}
                                    {item.harvest_method === 'gps' && <span aria-hidden="true" className="absolute top-0 left-0 rounded bg-emerald-800 px-0.5 text-[9px] leading-tight text-white">現地</span>}
                                </button>
                            </li>
                        );
                    })}
                </ul>}
                {selected && <div ref={bubble} id={bubbleId} className="pointer-events-none absolute z-10 w-max max-w-full -translate-y-full rounded bg-stone-800 px-2 py-1 text-center text-xs leading-snug text-white shadow-md">
                    <strong className="block">{selected.name ?? '？？？'}</strong>
                    {selected.unit_weight !== undefined && <span className="block">重さ {selected.unit_weight.toLocaleString('ja-JP')}</span>}
                    <span className="text-amber-100">{slotLabel(selected)}</span>
                    <span aria-hidden="true" className="absolute top-full left-[var(--arrow-x)] size-2 -translate-1/2 rotate-45 bg-stone-800" />
                </div>}
            </div>
        </section>
    );
}
