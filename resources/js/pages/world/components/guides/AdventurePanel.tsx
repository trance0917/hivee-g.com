import axios from 'axios';
import {useEffect, useRef, useState} from 'react';

type Reward = {key:string; label:string; item:string; quantity:number; ready:boolean; claimed:boolean};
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
                setMessage(action.item+' ×'+action.quantity+' を倉庫に届けました。');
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
            <div className="min-w-0 break-all leading-5">{r.label}<small className="block text-stone-600">{r.item} ×{r.quantity}</small></div>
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
            {data.rewards.length > 3 && <h4 className="font-bold">運営からの贈り物</h4>}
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
