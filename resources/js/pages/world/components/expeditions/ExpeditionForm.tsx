import { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { duration, effects, type Options, type Trip, type Supply } from './types';

type Props = { editing: boolean; hex: string; scope: string; group?: Trip; initialFairy?: number; onBooked: (id: number) => void; setBusy: (value: boolean) => void };
export function SharedEffects({items}: { items: Supply[] }) {
    const { bells, nectar } = effects(items);
    return <p className="rounded bg-[#f1e9d5] px-3 py-2 text-sm text-[#654e2e]">全員の通常抽選 ＋{bells}回　／　{nectar > 100 ? '獲得EXP ×' + nectar/100 : '花蜜枠は空いています'}</p>;
}
export function Contributions({trip}: {trip: Trip}) {
    return <ul className="space-y-1">{trip.members.map(m => <li key={m.id} className="rounded border border-amber-200/70 px-2 py-1">
        <strong>{m.name}</strong> Lv {m.level} <small>・{m.owner}{m.host && '（主催）'}</small>
        {m.supplies.map(s => <div className="flex items-center gap-2 text-xs" key={s.item_id}>
            <img alt="" className="size-6" src={'/assets/images/items/consumable/'+s.code+'.webp'}/>{s.name} ×{s.quantity}
        </div>)}</li>)}</ul>;
}
export default function ExpeditionForm({editing,hex, scope, group, initialFairy, onBooked, setBusy}: Props) {
    const [options,setOptions] = useState<Options|null>(null);
    const [mode,setMode] = useState<'solo'|'group'>('solo');
    const [selected,setSelected] = useState<number|undefined>(initialFairy);
    const own = editing ? group?.members.find(m=>m.id===initialFairy) : undefined;
    const [counts,setCounts] = useState<Record<number,number>>(()=>Object.fromEntries((own?.supplies??[]).map(s=>[s.item_id,s.quantity])));
    const [title,setTitle] = useState('');
    const [minutes,setMinutes] = useState(5);
    const [error,setError] = useState('');
    const [sending,setSending] = useState(false);
    const pending = useRef(false);
    const intent = useRef({signature:'',reference:''});
    const [revision,reload] = useState(0);
    const url = '/api/villages/'+encodeURIComponent(hex)+'/expeditions';
    const joining = editing ? undefined : group?.id;
    const memberCount = group?.members.length;
    useEffect(() => {
        const controller = new AbortController();
        axios.get<Options>(url,{signal:controller.signal,loadingScope:scope,params:joining ? {join:joining} : {}}).then(r=>setOptions(r.data))
            .catch(()=>{ if(!controller.signal.aborted) setError('収穫先の情報を取得できませんでした。'); });
        return ()=>controller.abort();
    },[url,scope,revision,joining,memberCount]);
    const fairies = options?.fairies.filter(f => group ? f.origin === group.origin : mode === 'group' ? f.origin !== hex : true) ?? [];
    const fairy = fairies.find(f=>f.id===selected) ?? fairies[0];
    const stock = [...(options?.inventory ?? [])].map(s=>({...s,available:Number(s.available)}));
    for (const item of own?.supplies ?? []) {
        const existing=stock.find(s=>s.id===item.item_id);
        if(existing) existing.available+=item.quantity;
        else stock.push({...item,id:item.item_id,available:item.quantity});
    }
    const already = group?.members.filter(m=>m!==own).flatMap(m=>m.supplies) ?? [];
    const offered = stock.filter(s=>counts[s.id]>0).map(s=>({...s,item_id:s.id,quantity:counts[s.id]}));
    const party = [...already,...offered];
    const personal = effects(offered);
    const nectarTaken = effects(party).nectar > 100;
    async function submit() {
        if ((!fairy && !own) || pending.current) return;
        pending.current = true; setSending(true); setBusy(true); setError('');
        const body = {character_id:own?.id??fairy?.id, supplies:offered.map(s=>({item_id:s.item_id,quantity:s.quantity})),mode,title,minutes};
        const signature = JSON.stringify(body);
        if (signature !== intent.current.signature) intent.current = {signature, reference:crypto.randomUUID?.() ??
            'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c=>{const n=crypto.getRandomValues(new Uint8Array(1))[0]&15;return (c==='x'?n:(n&3)|8).toString(16);})};
        try {
            if (own && group) {
                await axios.put('/api/expeditions/'+group.id+'/members/'+own.id,{supplies:body.supplies},{loadingScope:scope});
                onBooked(group.id);
                return;
            }
            const {data} = await axios.post(group ? '/api/expeditions/'+group.id+'/members' : url,{...body,reference:intent.current.reference},{loadingScope:scope});
            onBooked(data.id);
        } catch(e) {
            setError(axios.isAxiosError(e) ? e.response?.data?.message ?? '通信に失敗しました。もう一度お試しください。' : '受付できませんでした。');
            reload(v=>v+1);
        } finally { pending.current=false; setSending(false); setBusy(false); }
    }
    return <div className="space-y-4">
        {group && <><p>{group.title || '合同収穫'} · {group.members.length} / 3体</p><Contributions trip={group}/></>}
        {options && <><p>収穫先　<strong>{options.destination}</strong></p>
        {!group && <div className="grid grid-cols-2 gap-1" aria-label="収穫方法">
            {(['solo','group'] as const).map(k=><button className="exp-choice" aria-pressed={mode===k} key={k}
                disabled={k==='group' && !options.fairies.some(f=>f.origin!==hex)} onClick={()=>setMode(k)}>{k==='solo'?'単独収穫':'合同収穫'}</button>)}</div>}
        {!editing && <fieldset className="exp-section"><legend>向かわせる妖精</legend>
            {fairies.length>1 && <small>収穫先に近い順</small>}
            <div className="exp-fairies">{fairies.map(f=><button key={f.id} type="button" className="exp-choice flex w-full items-center gap-2 text-left"
                aria-pressed={fairy?.id===f.id} disabled={fairies.length===1} onClick={()=>setSelected(f.id)}>
                <img className="size-6" alt={f.specialty===1?'狩猟系':'採集系'} src={'/assets/images/characters/emblem-'+(f.specialty===1?'hunter':'gatherer')+'.png'}/>
                <span>{f.name}　Lv {f.level}<small className="block">{f.station}</small></span><small className="ml-auto">{f.steps}マス</small></button>)}</div>
            {!fairy && <p>この収穫先に出発できる妖精がいません。</p>}
        </fieldset>}
        {mode==='group' && !group && <div className="flex flex-wrap gap-3"><label>募集タイトル
            <input className="exp-input" maxLength={30} value={title} onChange={e=>setTitle(e.target.value)} placeholder="30文字まで・任意"/></label>
            <fieldset><legend>募集時間</legend><div className="flex gap-1">{[3,5,10,15,30].map(n=><button type="button" key={n} aria-pressed={minutes===n} className="exp-choice" onClick={()=>setMinutes(n)}>{n}分</button>)}</div></fieldset></div>}
        <fieldset className="exp-section"><legend>インベントリの持ち込み品</legend><small>鈴は妖精ごとに＋3回まで、花蜜は遠征全体で1個まで</small>
            <div className="exp-stock">{stock.map(s=>{const n=counts[s.id]??0;const bell=s.effect==='additional_harvest_draws';return <div key={s.id} className="exp-stock-card" data-picked={n>0}>
                <img alt="" className="size-9" src={'/assets/images/items/consumable/'+s.code+'.webp'}/>
                <span className="flex-1">{s.name}<small className="block">{bell?'通常抽選 ＋'+s.value+'回':'EXP ×'+s.value/100} ・ 所持 {s.available}</small></span>
                <div className="exp-quantity"><button className="exp-step" aria-label={s.name+'を減らす'} disabled={!n} onClick={()=>setCounts({...counts,[s.id]:n-1})}>−</button>
                {n}<button className="exp-step" aria-label={s.name+'を増やす'} disabled={n>=s.available || (bell?personal.bells+s.value>3:nectarTaken)} onClick={()=>setCounts({...counts,[s.id]:n+1})}>＋</button></div></div>})}</div>
            {!stock.length && <p>持ち込み可能な品はありません。</p>}</fieldset>
        <SharedEffects items={party}/>
        {!editing && fairy && <small>{group?'この編成での見積もり':mode==='solo'?'1分後に出発':'満員または締切で出発'}　往路 {duration(fairy.out)} ／ 復路 {duration(fairy.back)}</small>}
        <button type="button" className="world-primary-button w-full" disabled={(!fairy&&!own)||sending} onClick={submit}>
            {editing?'変更を保存':group?(group.members.length===2?'参加して出発':'参加する'):mode==='group'?'同行を募集する':'出発を予約する'}</button></>}
        {error && <p role="alert" className="text-red-700">{error}</p>}
    </div>;
}
