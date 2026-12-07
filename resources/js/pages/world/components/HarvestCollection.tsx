import axios from 'axios';
import { useEffect, useState } from 'react';
import SocialDialog from './social/SocialDialog';
import { ItemImage, slotLabel, type HarvestItem } from './panels/VillageHarvestItems';
import { rarities } from './itemRarity';
import { VILLAGE_STOCK_CHANGED } from '../villageStockEvents';

type Entry = HarvestItem & { description?: string | null; quantity: number; terrain_code?: string; terrain_name?: string };
type Collection = { terrain: Entry[]; village: Entry[] };

function entryKey(item: Entry) {
    return item.source === 'village' ? item.code : [item.terrain_code, item.specialty, item.rarity].join('/');
}

export default function HarvestCollection({ close }: { close: () => void }) {
    const [data, setData] = useState<Collection | null>(null);
    const [section, setSection] = useState<keyof Collection>('terrain');
    const [terrain, setTerrain] = useState('');
    const [selection, setSelection] = useState<string>();
    const [revision, refresh] = useState(0);
    const [error, setError] = useState(false);
    useEffect(() => {
        const update = () => refresh(n => n + 1);
        window.addEventListener(VILLAGE_STOCK_CHANGED, update);
        window.addEventListener('focus', update);
        return () => {
            window.removeEventListener(VILLAGE_STOCK_CHANGED, update);
            window.removeEventListener('focus', update);
        };
    }, []);
    useEffect(() => {
        const controller = new AbortController();
        setError(false);
        axios.get<Collection>('/api/world/harvest-collection', { signal: controller.signal, loadingScope: false })
            .then(({data}) => { if (!controller.signal.aborted) setData(data); })
            .catch(() => { if (!controller.signal.aborted) setError(true); });
        return () => controller.abort();
    }, [revision]);

    const terrains = new Map(data?.terrain.map(i => [i.terrain_code!, i.terrain_name!]));
    const activeTerrain = terrains.has(terrain) ? terrain : data?.terrain[0]?.terrain_code;
    const entries = section === 'terrain' ? data?.terrain.filter(i => i.terrain_code === activeTerrain) ?? [] : data?.village ?? [];
    const selected = entries.find(i => entryKey(i) === selection);
    return <SocialDialog title="アイテム図鑑" close={close}>
        <div role="group" aria-label="図鑑の種類" className="mb-3 flex gap-1 border-b border-amber-800/20 pb-2">
            {(['terrain', 'village'] as const).map(key => <button key={key} aria-pressed={section === key}
                onClick={() => { setSection(key); setSelection(undefined); }}
                className="rounded border border-amber-800/30 px-3 py-2 aria-pressed:bg-[#695335] aria-pressed:text-white">
                {key === 'terrain' ? '地形の収穫物' : '村独自アイテム'}
            </button>)}
        </div>
        {error && <p role="alert">図鑑を読み込めませんでした。 <button className="underline" onClick={() => refresh(n=>n+1)}>再読み込み</button></p>}
        {!data && !error && <p role="status">図鑑を読み込んでいます。</p>}
        {data && <>
            {section === 'terrain' && <div className="my-3 flex flex-wrap items-center justify-between gap-2">
                <label>地形 <select value={activeTerrain ?? ''} className="rounded border border-amber-800/30 bg-amber-50 px-2 py-1"
                    onChange={e => {setTerrain(e.target.value); setSelection(undefined);}}>
                    {Array.from(terrains, ([code, name]) => <option key={code} value={code}>{name}</option>)}
                </select></label>
                <span className="text-sm">発見 {entries.filter(i => i.name).length} / {entries.length}</span>
            </div>}
            <ul className="grid max-h-[44dvh] grid-cols-2 gap-2 overflow-y-auto p-1 sm:grid-cols-4">
                {entries.map(item => <li key={entryKey(item)}><button type="button" aria-pressed={selected === item}
                    onClick={() => setSelection(entryKey(item))}
                    className="flex h-full w-full flex-col items-center gap-1 rounded border border-amber-900/15 bg-white/60 p-2 hover:bg-amber-50 aria-pressed:ring-2 aria-pressed:ring-amber-700">
                    <span data-rarity={item.rarity} className={'item-rarity-frame relative grid size-12 place-items-center rounded border p-1 ' + rarities[item.rarity].frame}>
                        <ItemImage item={item}/>{section === 'village' && <span className="village-unique-badge">★</span>}
                    </span>
                    <span>{item.name ?? '？？？'}</span>
                    <span className="text-xs text-stone-600">{slotLabel(item)}</span>
                </button></li>)}
            </ul>
            {!entries.length && <p className="py-6 text-center">{section === 'village' ? '村独自アイテムを入手すると、ここに記録されます。' : '収穫品が登録されていません。'}</p>}
            {selected && <section aria-live="polite" className="mt-3 rounded border border-amber-800/25 bg-white/70 p-3">
                <h3 className="font-bold">{selected.name ?? '？？？'}</h3>
                {selected.name ? <>
                    <p className="my-1">{selected.description || 'この品目の説明はまだ登録されていません。'}</p>
                    <p className="text-sm">重さ {selected.unit_weight?.toLocaleString('ja-JP')}　累計収穫 {selected.quantity.toLocaleString('ja-JP')}個</p>
                </> : <p>収穫して持ち帰ると記録されます。</p>}
            </section>}
        </>}
    </SocialDialog>;
}
