import axios from 'axios';
import {useEffect, useRef, useState} from 'react';
import {ItemThumbnail} from '../ItemArtwork';
import type {ItemRarity} from '../itemRarity';

type GiftItem = {item_id:number; code:string; category:string; rarity:ItemRarity; name:string; quantity:number};
type Reward = {key:string; label:string; item:string|null; quantity:number; ready:boolean; claimed:boolean;
    items?:GiftItem[]; coins?:number; message?:string|null; available_at?:string; expires_at?:string|null};
type Recipe = {id:number; name:string; output_quantity:number; ingredients:{name:string; quantity:number; owned:number}[]};
type Guide = {steps:[string,boolean][]; day:string; rewards:Reward[]; recipes:Recipe[]};
const button = 'min-h-10 shrink-0 rounded-md bg-[#305646] px-3 text-xs text-white disabled:bg-stone-200 disabled:text-stone-600';

export default function AdventurePanel() {
    const [data, setData] = useState<Guide>();
    const [message, setMessage] = useState('');
    const [busy, setBusy] = useState(false);
    const [recipeId, setRecipe] = useState<number>();
    const [refresh, reload] = useState(0);
    const pending = useRef(false);
    const selected = data?.recipes.find(recipe => recipe.id === recipeId) ?? data?.recipes[0];

    useEffect(() => {
        const abort = new AbortController();
        axios.get<Guide>('/api/adventure', {signal:abort.signal}).then(result => {
            if (!abort.signal.aborted) setData(result.data);
        }).catch(() => { if (!abort.signal.aborted) setMessage('進み具合を読み込めませんでした。'); });
        return () => abort.abort();
    }, [refresh]);

    async function send(action: Reward | Recipe) {
        if (pending.current) return;
        pending.current = true;
        setBusy(true);
        setMessage('');
        try {
            if ('key' in action) {
                await axios.post('/api/adventure/claim', {key:action.key});
                // 配布分は倉庫と無償コイン残高に別々に入る。受取後も内容を確認できるようにする。
                const received = action.items?.map(i=>i.name+' ×'+i.quantity);
                if (action.coins) received?.unshift('無償コイン '+action.coins.toLocaleString()+'枚');
                setMessage(received ? received.join('、')+' を受け取りました。' : action.item+' ×'+action.quantity+' を倉庫に届けました。');
            } else {
                // 通信が途切れても同じ製作を再確認するまで受付番号を保持する。
                const key = 'hivee-spirit-recipe-'+action.id;
                const reference = sessionStorage.getItem(key) ?? crypto.randomUUID();
                sessionStorage.setItem(key, reference);
                await axios.post('/api/workshop/crafts', {reference, recipe_id:action.id, expected_cost:action.ingredients[0].quantity});
                sessionStorage.removeItem(key);
                setMessage(action.name+' ×'+action.output_quantity+' を製作しました。');
            }
        } catch (e) {
            setMessage(axios.isAxiosError(e) && e.response?.status === 409 ? e.response.data.message : '通信を確認してもう一度お試しください。');
        } finally {
            pending.current = false;
            setBusy(false);
            reload(n => n + 1);
        }
    }

    function rewardRow(r: Reward) {
        return <div className="flex flex-wrap items-center justify-between gap-1 border-t border-amber-900/15 py-2" key={r.key}>
            <div className="min-w-0 flex-1 basis-44 break-all leading-5">{r.label}
                {r.items ? <>
                    <small className="block text-stone-600">{r.available_at?.slice(0,16)} 配布</small>
                    {r.message && <p className="my-1 whitespace-pre-wrap text-sm">{r.message}</p>}
                    <div className="my-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                        {!!r.coins && <strong className="text-amber-900">無償コイン {r.coins.toLocaleString()}枚</strong>}
                        {r.items.map(i=><span key={i.item_id} className="inline-flex items-center gap-1">
                            <ItemThumbnail item={i} className="size-9"/>{i.name} ×{i.quantity}
                        </span>)}
                    </div>
                    <small className={r.expires_at ? 'text-amber-900' : 'text-stone-600'}>
                        受取期限　{r.expires_at ? r.expires_at.slice(0,16)+'（日本時間）' : '無期限'}
                    </small>
                </> : <small className="block text-stone-600">{r.item} ×{r.quantity}</small>}
            </div>
            <button type="button" disabled={busy || r.claimed || !r.ready} className={button} onClick={() => send(r)}>
                {r.claimed ? '受取済み' : r.ready ? '受け取る' : '未達成'}
            </button>
        </div>;
    }

    if (!data) return message ? <p>{message} <button className="underline" onClick={() => { setMessage(''); reload(n=>n+1); }}>再読込</button></p> : <p>進み具合を確認中…</p>;
    const done = data.steps.filter(s=>s[1]).length;
    return <section className="space-y-2">
        <details open={!data.rewards[0].claimed} className="rounded-lg border border-[#c8b790] bg-amber-50/60 px-3">
            <summary className="cursor-pointer py-2 font-semibold text-emerald-950">はじめての冒険　{done} / {data.steps.length}</summary>
            <ol className="mb-2 leading-6">{data.steps.map(([label, ok])=><li key={label} className={ok ? 'text-emerald-800' : ''}>
                <span aria-label={ok ? '達成' : '未達成'}>{ok ? '✓' : '○'}</span> {label}</li>)}</ol>
            {rewardRow({...data.rewards[0],label:'初回報酬'})}
        </details>
        <details className="rounded-lg border border-amber-900/20 px-3">
            <summary className="cursor-pointer py-2 font-semibold">デイリーと贈り物 <span className="whitespace-nowrap text-xs text-emerald-800">（{data.rewards.slice(1).filter(r=>r.ready && !r.claimed).length}件）</span></summary>
            <small>{data.day} 分・日本時間0時更新</small>
            {data.rewards.slice(1,3).map(rewardRow)}
            {data.rewards.length > 3 && <>
                <h4 className="font-bold">運営からの贈り物</h4>
                <small>アイテムは倉庫へ、無償コインはショップ残高に入ります。</small>
            </>}
            {data.rewards.slice(3).map(rewardRow)}
        </details>
        {selected && <details className="rounded-lg border border-amber-900/20 px-3 pb-1">
            <summary className="cursor-pointer py-2 font-semibold">討伐工房</summary>
            <p>ボスのエピック素材から霊晶を精製し、武器に加工できます。倉庫の素材を使います。</p>
            <select aria-label="討伐工房の製作レシピ" className="my-2 min-h-11 w-full rounded border border-amber-800/30 bg-white px-1"
                disabled={busy} value={selected.id} onChange={e=>setRecipe(Number(e.target.value))}>
                {data.recipes.map(r=><option key={r.id} value={r.id}>{r.ingredients.map(i=>i.name+' ×'+i.quantity).join(' ＋ ')} → {r.name}</option>)}
            </select>
            {selected.ingredients.map(i=><p key={i.name}>{i.name}　所持 {i.owned} / 必要 {i.quantity}</p>)}
            <button type="button" className={button+' my-2 w-full'} disabled={busy || !selected.ingredients.length || selected.ingredients.some(i=>i.owned<i.quantity)}
                onClick={()=>send(selected)}>{selected.name} ×{selected.output_quantity} を製作する</button>
        </details>}
        <p role="status" className="text-sm font-semibold text-emerald-900">{message}</p>
        <p className="flex flex-wrap justify-between gap-2 text-xs underline underline-offset-4"><a href="/faq" target="_blank" rel="noopener">よくある質問</a>
            <a href="/contact" target="_blank" rel="noopener">お問い合わせ</a>
            <button onClick={()=>{setMessage('');reload(n=>n+1);}} disabled={busy}>状況を更新</button></p>
    </section>;
}
