import {useState} from 'react';
import axios from 'axios';
import {path,when,type Fairy,type Detail,type Act,type Supply,type Party} from './state';
import {bossHit} from './bossProgress';
import {travelDuration} from '../panels/travelDuration';

function Limit({max,value,set}:{max:number;value:number;set:(n:number)=>void}) {
    return <label>攻撃回数　{max===1?'1回':<select value={value} onChange={e=>set(Number(e.target.value))}>
        {Array.from({length:max},(_,i)=><option key={i} value={i+1}>{i+1}回{i+1===max?'（最大）':''}</option>)}
    </select>}</label>;
}

// 予測は単独で攻撃できた場合の上限。最後の一撃で終了する場合は反撃なし。
function Forecast({hp,hit,taken,limit,boss,exp}:{hp:number;hit:number;taken:number;limit:number;boss:number;exp:number}){
    let left=hp, damage=0, count=0;
    while(count<limit && left>0 && damage<boss){
        damage=Math.min(boss,damage+hit);count++;
        if(damage<boss)left=Math.max(0,left-taken);
    }
    return <div className="raid-forecast"><span>次回の予測</span><b>{count}撃 · {damage.toLocaleString()}ダメージ</b>
        <span className={left?'':'text-red-700'}>残りHP {left}</span><span>EXP ＋{count*exp}</span></div>;
}
export function Heals({items,heal}:{items:Supply[];heal:(s:Supply)=>void}){
    return <div className="flex flex-wrap gap-1">{items.filter(s=>s.kind==='heal').map(s=>
        <button type="button" className="raid-btn" key={s.code} onClick={()=>heal(s)} title={s.name}>
            <img alt="" width="24" src={'/assets/images/items/consumable/'+s.code+'.webp'}/>HP＋{s.value}（{s.count}）</button>)}</div>;
}

export function Deploy({data,act,headers}:{data:Detail;act:Act;headers:Record<string,string>}){
    const [selected,select]=useState<number>();
    const [chosen,choose]=useState<Supply[]>([]);
    const [limit,setLimit]=useState<number>();
    const {event:e,fairies,items}=data;
    const rules=e.rules;
    const last=e.starts_at+Math.floor((e.ends_at-e.starts_at)/e.period)*e.period;
    const ready=(f:Fairy)=>f.hp*2>=f.max && f.seconds!=null && data.now+f.seconds<=last;
    const f=fairies.find(x=>x.id===selected)??fairies.find(ready)??fairies[0];
    if(!f)return <p className="text-stone-600">派遣できる妖精はいません。</p>;
    const supplies=chosen.filter(s=>items.some(i=>i.code===s.code));
    const buff=(key:string)=>supplies.find(s=>s.kind===key)?.value??0;
    const cap=1+Math.floor(f.level/12)+buff('wing');
    const count=Math.min(limit??cap,cap);
    // 地形補正はレア率と共通。派遣済みの妖精の予測には保存済みの1撃をそのまま使う。
    const affinity=f.type===1?rules.hunt:rules.gather;
    const hit=bossHit(f.level,f.weapon,buff('fruit'),affinity,rules.terrain_bonus_percent);
    const taken=Math.floor(rules.counter*(100-buff('guard'))/100);
    const max=Math.floor((90+10*f.level)*(100+f.armor)*(100+buff('dew'))/10000);
    const toggle=(item:Supply)=>{
        const next=supplies.filter(s=>s.kind!==item.kind);
        if(!supplies.some(s=>s.code===item.code))next.push(item);
        choose(next);
        if(count===cap)setLimit(undefined);
    };
    return <section>
        <h3>派遣する妖精</h3>
        <div className="raid-grid">{fairies.map(row=><button key={row.id} className="raid-card" aria-pressed={f.id===row.id}
            onClick={()=>{select(row.id);setLimit(undefined);choose([]);}}>
            <span><b>{row.name}</b>　Lv {row.level} · {row.type===1?'狩猟':'採集'}<small>HP {row.hp} / {row.max}</small></span>
            {/* 駐屯地から遠くても徒歩経路があれば往復時間を示し、間に合わない場合は最終戦を案内する。 */}
            <small className="text-right tabular-nums">{row.seconds==null?'経路なし':<>
                行き {travelDuration(row.seconds)}
                {row.back!=null && <span className="block">帰り {travelDuration(row.back)}</span>}
                {row.seconds+data.now>last && <span className="block text-red-800">最終戦に間に合いません</span>}
            </>}</small>
        </button>)}</div>
        {f.hp<f.max && <Heals items={items} heal={item=>act(()=>axios.post(path+'/base/'+f.id,{code:item.code,revision:f.revision}))}/>}
        <h3>持ち込み品 <small>各効果1点 · 派遣中は連戦でも有効</small></h3>
        <div className="raid-grid">{items.filter(i=>i.kind!=='heal').map(item=><button className="raid-card" key={item.code} onClick={()=>toggle(item)}
            aria-pressed={supplies.some(s=>s.code===item.code)}>
            <img alt="" width="41" src={'/assets/images/items/consumable/'+item.code+'.webp'}/>
            <span className="grow">{item.name}<small>{item.label}</small></span>×{item.count}</button>)}</div>
        {!items.some(i=>i.kind!=='heal') && <p className="text-stone-500">持ち込める品はありません。手ぶらで参加できます。</p>}
        <div className="mt-3 flex flex-wrap items-center justify-between gap-2">
            <Limit max={cap} value={count} set={n=>setLimit(n===cap?undefined:n)}/>
            <span>HP {f.hp} / {max}　1撃 {hit}　反撃 {taken}</span>
        </div>
        {rules.terrain_bonus_percent>0 && <p className="mt-1 text-sm text-emerald-800">
            所属村の地形で攻撃力＋{rules.terrain_bonus_percent}%　1撃 {bossHit(f.level,f.weapon,buff('fruit'),affinity,0)} → <strong>{hit}</strong>
        </p>}
        <Forecast hp={f.hp} hit={hit} taken={taken} limit={count} boss={e.hp} exp={rules.exp}/>
        <p className="text-xs text-red-800">戦闘不能になると、50%の確率でバッグの中身をすべて失います。装備と倉庫は対象外です。</p>
        <button className="raid-primary" disabled={!ready(f) || data.now>=e.next_at} onClick={()=>act(async()=>{
            await axios.post(path+'/'+e.id+'/sorties',{reference:crypto.randomUUID(),character:f.id,limit:count,supplies:supplies.map(s=>s.code)},{headers});
            choose([]);setLimit(undefined);
        })}>{f.hp*2<f.max?'派遣にはHPが50%以上必要です':f.name+'を派遣する'}</button>
    </section>;
}

export function Waiting({s,data,act}:{s:Party;data:Detail;act:Act}){
    const [limit,set]=useState(s.hit_limit);
    const {event:e,now,items}=data;
    const {hit,taken,cap}=s.stats;
    const waiting=!s.returns_at && s.arrives_at<=now;
    function change(action:string,extra:object={}){
        return act(()=>axios.patch(path+'/'+e.id+'/sorties/'+s.id,{action,next:e.next_at,revision:s.revision,...extra}));
    }
    return <section className="raid-member">
        <div className="flex flex-wrap items-center justify-between gap-1"><strong>{s.stats.name}　Lv {s.stats.level}</strong>
            <b>HP {s.hp} / {s.stats.max}</b>
            <span>{s.settled_at?'帰着済み':s.returns_at?'帰着予定 '+when(s.returns_at):waiting?'現地待機中':'到着予定 '+when(s.arrives_at)}</span>
        </div>
        <p>累計 {s.damage.toLocaleString()}ダメージ　通常EXP ＋{s.xp}{s.lost?'　戦闘不能で荷物を失いました':s.reason==='defeat'?'　戦闘不能':''}</p>
        {s.last_round && <small>前回 {when(s.last_round.time)}　{s.last_round.hits} / {s.last_round.limit}撃 · {s.last_round.damage}ダメージ</small>}
        {waiting && now<e.next_at && <>
            <div className="my-2 flex flex-wrap items-center gap-2"><Limit max={cap} value={limit} set={set}/>
                {cap>1 && <button className="raid-btn" disabled={limit===s.hit_limit} onClick={()=>change('limit',{limit})}>回数を変更</button>}
                <small>現在 {s.hit_limit}回</small></div>
            <Forecast hp={s.hp} hit={hit} taken={taken} limit={limit} boss={e.hp} exp={e.rules.exp}/>
            {s.hp<s.stats.max && <Heals items={items} heal={i=>change('heal',{code:i.code})}/>}
        </>}
        {!s.returns_at && now<e.next_at && <button className="mt-1 underline" onClick={()=>{if(confirm(s.stats.name+'を駐屯地に帰還させますか？'))void change('return');}}>駐屯地へ帰還</button>}
        {s.returns_at && !s.damage && s.stats.items.length>0 && <small>持ち込み品は帰着時に返却</small>}
    </section>;
}
