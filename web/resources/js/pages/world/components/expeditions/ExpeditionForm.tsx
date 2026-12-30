import { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { ItemThumbnail } from '../ItemArtwork';
import CharacterName, { fairyAppearance, SpecialtyEmblem } from '../panels/CharacterName';
import { rarities, type ItemRarity } from '../itemRarity';
import { duration, effects, type Fairy, type FairyChoice, type Options, type Trip, type Supply } from './types';

type Props = { editing: boolean; hex: string; scope: string; group?: Trip; initialFairy?: number; onBooked: (id: number, fairy?: number) => void; setBusy: (value: boolean) => void; refresh: () => Promise<void> };

// 系統は編成内で共有し、地形は本人の所属村だけを使う。表示にはサーバーの抽選率をそのまま使う。
function ExpeditionBonuses({ fairy, options, group }: { fairy: Fairy; options: Options; group: boolean }) {
    const terrain = options.terrain_bonus_percent;
    return <section className="exp-bonuses" aria-label="遠征ボーナス" aria-live="polite" aria-atomic="true">
        <h3>遠征ボーナス <small>{group ? '現在の編成での見込み' : '単独収穫'}</small></h3>
        <dl className="exp-bonus-effects">
            {fairy.hunting_bonus_percent > 0 && <div><dt>狩猟・移動速度</dt><dd>＋{fairy.hunting_bonus_percent}%</dd></div>}
            {fairy.gathering_bonus_percent > 0 && <div><dt>採集・レア以上</dt><dd>＋{fairy.gathering_bonus_percent}%</dd></div>}
            {/* 収穫先のレア補正と、経路全体の移動短縮を区別する。 */}
            <div><dt>収穫先の地形{options.terrain_name && '（'+options.terrain_name+'）'}</dt><dd>{terrain ? 'レア以上 ×'+(1 + terrain / 100).toFixed(2) : 'レア補正なし'}</dd></div>
        </dl>
        <p>{fairy.name}の出現率 <small>通常抽選1回あたり</small></p>
        <dl className="exp-bonus-rates">
            {(Object.keys(rarities) as ItemRarity[]).map(key => <div key={key} data-grade={key}>
                <dt>{rarities[key].label}</dt><dd>{fairy.drop_rates[key]}%</dd>
            </div>)}
        </dl>
    </section>;
}

export function SharedEffects({items, group, companions = 0}: { items: Supply[]; group: boolean; companions?: number }) {
    const { bells, nectar } = effects(items);
    if (!bells && !companions && nectar <= 100) return null;
    const prefix = group ? '全員の' : '';
    const labels = [(bells + companions > 0) && prefix + '収穫数 ＋' + (bells + companions) + '個', nectar > 100 && prefix + '獲得EXP ×' + Number((nectar / 100).toFixed(3))];
    return <p className="rounded bg-[#f1e9d5] px-3 py-2 text-sm text-[#654e2e]">{labels.filter(Boolean).join('　／　')}</p>;
}
export function Contributions({trip}: {trip: Trip}) {
    return <section><h3 className="mb-1 font-semibold">参加者</h3>
        <ul className="space-y-1">{trip.members.map(m => <li key={m.id} className="rounded border border-amber-200/70 px-2 py-1">
        <CharacterName name={m.name} specialty={m.specialty} level={m.level} compact/> <small>・{m.owner}{m.host && '（主催）'}</small>
        {trip.mode === 'group' && <small className="ml-2">{m.settled_at ? '帰着済み' : m.awaiting_host ? '合流待ち'
            : m.returns_at && trip.state === 'returning' ? '帰着予定 '+new Date(m.returns_at).toLocaleTimeString('ja-JP')
            : m.arrives_at && (trip.state === 'waiting' || trip.state === 'outbound') ? '到着予定 '+new Date(m.arrives_at).toLocaleTimeString('ja-JP') : ''}</small>}
        {m.supplies.length > 0 && <ul className="mt-1.5 grid gap-[6px]">{m.supplies.map(s => <li className="flex items-center gap-2 text-xs" key={s.item_id}>
            <ItemThumbnail className="size-6" item={{ ...s, category: 'consumable' }} />{s.name} ×{s.quantity}
        </li>)}</ul>}</li>)}</ul></section>;
}
export default function ExpeditionForm({editing,hex, scope, group, initialFairy, onBooked, setBusy, refresh}: Props) {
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
    // 入れ替わりで人数が同じ場合も、参加中の妖精の段階に合った見積もりに更新する。
    const members = group?.members.map(m => [m.id, m.level, m.specialty].join(':')).join(',');
    useEffect(() => {
        const controller = new AbortController();
        axios.get<Options>(url,{signal:controller.signal,loadingScope:scope,params:joining ? {join:joining} : {}}).then(r=>setOptions(r.data))
            .catch(()=>{ if(!controller.signal.aborted) setError('収穫先の情報を取得できませんでした。'); });
        return ()=>controller.abort();
    },[url,scope,revision,joining,members]);
    const matchesOrigin = (f: { origin: string }) => group ? true : mode === 'solo' || f.origin !== hex;
    const fairies = options?.fairies.filter(matchesOrigin) ?? [];
    const fullFairies = options?.full_fairies?.filter(matchesOrigin) ?? [];
    const choices: FairyChoice[] = [
        ...[...fairies, ...fullFairies].sort((a, b) => a.steps - b.steps || a.id - b.id),
        ...(options?.out_of_range?.filter(matchesOrigin) ?? []),
        ...(options?.busy_fairies ?? []),
    ];
    const fairy = fairies.find(f=>f.id===selected) ?? (initialFairy === undefined ? fairies[0] : undefined);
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
    const nectarTaken = personal.nectar > 100;
    const departureWait = group ? 0 : mode === 'group' ? minutes * 60 : options?.solo_preparation_seconds ?? 0;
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
                onBooked(group.id, own.id);
                return;
            }
            const {data} = await axios.post(group ? '/api/expeditions/'+group.id+'/members' : url,{...body,reference:intent.current.reference},{loadingScope:scope});
            onBooked(data.id, body.character_id);
        } catch(e) {
            setError(axios.isAxiosError(e) ? e.response?.data?.message ?? '通信に失敗しました。もう一度お試しください。' : '受付できませんでした。');
            if (axios.isAxiosError(e) && (e.response?.status === 409 || e.response?.status === 404)) await refresh();
            reload(v=>v+1);
        } finally { pending.current=false; setSending(false); setBusy(false); }
    }
    return <div className="space-y-4">
        {group && <><p>{group.title || (group.mode === 'solo' ? '単独収穫' : '合同収穫')}{group.mode === 'group' && ' · '+group.members.length+' / 3体'}</p><Contributions trip={group}/></>}
        {options && <><p>収穫先　<strong>{options.destination}</strong></p>
        {!editing && fairy && <p className="rounded border-l-2 border-amber-700/60 bg-amber-50/70 px-3 py-2 text-[14px]">
            <strong>所要時間　{mode === 'group' && '約'}{duration(departureWait + fairy.out + options.harvest_seconds + fairy.back)}{group && ' ＋ 合流待ち'}</strong>
            <span className="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-[13px] text-stone-700">
                {!group && <span>出発待ち {mode === 'group' && '最長'}{duration(departureWait)}</span>}
                <span>往路 {duration(fairy.out)}</span><span>収穫 {duration(options.harvest_seconds)}</span><span>復路 {duration(fairy.back)}</span>
            </span>
        </p>}
        {!group && <label className="flex items-center gap-2">
            <input type="checkbox" role="switch" checked={mode === 'group'}
                disabled={mode === 'solo' && !options.fairies.some(f => f.origin !== hex)}
                onChange={e => setMode(e.target.checked ? 'group' : 'solo')} />
            合同収穫を受け入れる
        </label>}
        {mode==='group' && !group && <div className="exp-recruit-settings"><label>募集タイトル
            <input className="exp-input" maxLength={30} value={title} onChange={e=>setTitle(e.target.value)} placeholder="30文字まで・任意"/></label>
            <fieldset><legend>出発までの待ち時間</legend><div className="exp-recruit-minutes">{[1,3,5,10,15,30].map(n=><button type="button" key={n} aria-pressed={minutes===n} className="exp-choice" onClick={()=>setMinutes(n)}>{n}分</button>)}</div></fieldset></div>}
        {!editing && <fieldset className="exp-section"><legend>向かわせる妖精</legend>
            {initialFairy !== undefined && !fairy && <p role="status">選択した妖精はこの条件では出発できません。</p>}
            <div className="exp-fairies">{choices.map(f => {
                // 経路が見つかっても直線距離が上限を超える場合は選ばせない。
                const tooFar = f.distance !== undefined && f.range !== undefined && f.distance > f.range;
                const available = f.steps !== undefined && !f.bag && !tooFar;
                return <button key={f.id} type="button" className="exp-choice exp-fairy"
                    aria-pressed={available && fairy?.id === f.id} disabled={!available || (fairies.length === 1 && fairy?.id === f.id)} onClick={()=>setSelected(f.id)}>
                    <SpecialtyEmblem specialty={f.specialty} level={f.level} size="size-5" />
                    <span className="exp-fairy-name">{f.name} <small>Lv {f.level}</small>
                        {f.specialty_bonus_percent !== undefined && <span className="exp-personal-bonus">
                            第{fairyAppearance(f.specialty, f.level).grade}段階　{f.specialty === 1 ? '移動速度' : 'レア以上'}＋{f.specialty_bonus_percent}%
                        </span>}
                        {f.bag && <span className="block text-xs">{f.bag.weight > f.bag.capacity ? '重量オーバー' : 'カバン満杯'}
                            {'（'+f.bag.weight.toLocaleString('ja-JP')+' / '+f.bag.capacity.toLocaleString('ja-JP')+'）'}</span>}
                    </span>
                    <span className="exp-fairy-status">{tooFar ? '範囲外' : f.steps !== undefined ? '経路 '+f.steps+'マス' : '遠征中'}
                        {f.distance !== undefined && <small className="block">直線 {f.distance}／上限 {f.range}マス</small>}
                        {f.out !== undefined && <small className="block">片道 {duration(f.out)}</small>}
                        {f.steps === 0 && <small className="block">駐屯地収穫</small>}
                    </span>
                </button>;
            })}</div>
            {!fairy && <p>この収穫先に出発できる妖精がいません。</p>}
        </fieldset>}
        {!editing && fairy?.drop_rates && <ExpeditionBonuses fairy={fairy} options={options} group={!!group || mode === 'group'}/>}
        <fieldset className="exp-section"><legend>インベントリの持ち込み品</legend><small>鈴の収穫増加は合計3個まで。花蜜は妖精1体につき1個</small>
            <div className="exp-stock">{stock.map(s=>{const n=counts[s.id]??0;const bell=s.effect==='additional_harvest_draws';return <div key={s.id} className="exp-stock-card" data-picked={n>0}>
                <ItemThumbnail className="size-9" item={{ ...s, category: 'consumable' }} />
                <span>{s.name}<small className="block">{bell?'収穫数 ＋'+s.value+'個':'EXP ×'+s.value/100}</small></span>
                <div className="col-span-full mt-auto flex flex-wrap items-end justify-between gap-1">
                    <small className="text-stone-600">所持 {s.available.toLocaleString('ja-JP')}個</small>
                    <div className="exp-quantity"><button className="exp-step" aria-label={s.name+'を減らす'} disabled={!n} onClick={()=>setCounts({...counts,[s.id]:n-1})}>−</button>
                    {n}<button className="exp-step" aria-label={s.name+'を増やす'} disabled={n>=s.available || (bell?personal.bells+s.value>3:nectarTaken)} onClick={()=>setCounts({...counts,[s.id]:n+1})}>＋</button></div>
                </div></div>})}</div>
            {!stock.length && <p>持ち込み可能な品はありません。</p>}</fieldset>
        <SharedEffects items={party} companions={group ? group.members.length - (editing ? 1 : 0) : 0} group={group ? group.mode === 'group' : mode === 'group'}/>
        {!editing && !group && fairy && mode === 'group' && <small>3体そろうとすぐに出発します。</small>}
        <button type="button" className="world-primary-button w-full" disabled={(!fairy&&!own)||sending} onClick={submit}>
            {editing?'変更を保存':group?'参加して出発する':mode==='group'?'同行を募集する':'出発を予約する'}</button></>}
        {error && <p role="alert" className="text-red-700">{error}</p>}
    </div>;
}
