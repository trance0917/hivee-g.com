import axios from 'axios';
import {useCallback,useEffect,useRef,useState} from 'react';
import DismissibleDialog from '@/components/DismissibleDialog';
import ItemArtwork from '../ItemArtwork';
import {rarities} from '../itemRarity';
import PanelFrame from '../panels/PanelFrame';
import PanelGuide from '../guides/PanelGuide';
import {useBossBoard,path,when,message,type Detail,type Target,type Rules,type Fairy,type Supply,type Act} from './state';
import {OPEN_BOSS_CHAT} from '../panels/chatRoomState';
import {Deploy,Waiting,Heals} from './DispatchForm';
import {contributionPercent, nextBossPoll} from './bossProgress';
// 旧開催の履歴も新しい立ち絵を表示し、地図のモデルと同じ名前で解決する。
import {bossAssetUrl} from '../../bossAssets';
import './boss.css';

// 独自名の開催には読みを付けず、標準名だけにふりがなを表示する。
const readings: Record<string,string> = {衣蛸:'ころもだこ', 栄螺鬼:'さざえおに', 山童:'やまわろ', 烏天狗:'からすてんぐ'};
const grades=['normal','rare','super_rare','epic'] as const;
const pools=['参加','貢献','討伐'];
type RecordRow={id:number;name:string;code:string;start:number;end:number|null;hp:number;max:number};
function headers(target:Target):Record<string,string>{
    // 回復待ちの間に地図が同じ開催の署名を更新した場合は、最新のものを使う。
    const ticket=useBossBoard.getState().pins.find(pin=>pin.id===target.id)?.ticket ?? target.ticket;
    return ticket?{'X-Boss-Ticket':ticket}:{};
}

function Guide({rules:r}:{rules:Rules}){
    // 旧開催にも共通する参加列の長さで分割。アイテムの並びと等級には依存しない。
    const n=r.rates[0].length;
    const tables=[
        {title:'参加貢献ドロップ',items:r.loot.slice(0,n),columns:[0,1]},
        {title:'討伐ドロップ',items:r.loot.slice(n),columns:[2]},
    ];
    return <details className="raid-guide raid-loot">
        <summary>報酬の条件とドロップ率</summary>
        <p>1ダメージ以上で妖精ごとに参加報酬1個。時間切れでも獲得できます。</p>
        <p>討伐成功時は貢献率1・3・7・15・25%で貢献抽選が1〜5回。1%以上で討伐ドロップも1個獲得できます。</p>
        {/* すべての抽選列に補正が含まれるためブラウザ側では再計算しない。 */}
        {r.terrain_bonus_percent>0 && <p className="text-emerald-800">所属村の地形ボーナス　レア以上＋{r.terrain_bonus_percent}%（ノーマルの確率分が上限。初回派遣時に確定）</p>}
        {tables.map(({title,items,columns})=><table key={title}>
            <caption>{title}</caption>
            <thead><tr><th scope="col">品目</th>{columns.map(p=><th scope="col" key={p}>{pools[p]}</th>)}</tr></thead>
            <tbody>{items.map((item,i)=>{
                // 素材の等級は倉庫と同じ色と宝石数で表す。率は表内の品目順に対応する。
                const grade=grades.find(value=>value===item.rarity) ?? 'normal';
                const label=rarities[grade].label;
                return <tr key={item.code}>
                    <th scope="row">
                        {/* タップで自動フォーカスされない端末でも、素材を押すと等級名が読める。 */}
                        <button type="button" className="raid-material" data-rarity={grade} aria-label={item.name+'、'+label}
                            onClick={event=>event.currentTarget.focus({preventScroll:true})}>
                            <span className="raid-material-art item-rarity-frame" data-rarity={grade}>
                                <ItemArtwork item={{code:item.code, category:item.category ?? 'other'}}/>
                            </span>
                            <span>{item.name}</span>
                            <span className="raid-material-gems" aria-hidden="true">
                                {Array.from({length:grades.indexOf(grade)+1},(_,n)=><i key={n}/>)}
                            </span>
                            <span className="raid-material-hint" aria-hidden="true">{label}</span>
                        </button>
                    </th>
                    {columns.map(p=><td key={p}>{r.rates[p][i]}%</td>)}
                </tr>;
            })}</tbody>
        </table>)}
    </details>;
}
function History({act}:{act:Act}){
    const [rows,set]=useState<RecordRow[]>([]),[more,hasMore]=useState(false),[base,setBase]=useState<{fairies:Fairy[];items:Supply[]}>();
    const [error,fail]=useState('');
    const load=useCallback(async(before?:number)=>{
        const {data}=await axios.get<RecordRow[]>(path+'/history',{params:{before},loadingScope:false});
        set(old=>before?[...old,...data]:data);hasMore(data.length===30);
    },[]);
    const open=useBossBoard(s=>s.open);
    useEffect(()=>{
        const c=new AbortController();
        load().catch(e=>fail(message(e)));
        axios.get(path+'/base',{signal:c.signal,loadingScope:false}).then(r=>setBase(r.data)).catch(e=>{if(!c.signal.aborted)fail(message(e));});
        return ()=>c.abort();
    },[load]);
    return <>
        {error && <p role="alert">{error}</p>}
        <h3>討伐履歴</h3>
        {!rows.length && <p>地図でボスを見つけて妖精を派遣すると、ここに記録されます。</p>}
        {rows.map(row=><button key={row.id} className="raid-card mb-2 w-full" onClick={()=>open({id:row.id})}>
            <img alt="" className="rounded object-cover object-right" style={{width:80,height:50}} src={bossAssetUrl(row.code,'webp')}/>
            <span className="grow">{row.name}<small>{when(row.start)}〜　HP {row.hp} / {row.max}</small></span>
            <b>{row.end?row.hp?'時間切れ':'討伐成功':'出現中'} ›</b></button>)}
        {more && <button className="underline" onClick={()=>load(rows.at(-1)?.id).catch(e=>fail(message(e)))}>さらに表示</button>}
        <h3>駐屯中の妖精 · HP回復</h3>
        <p>1分ごとに所属村で3%、他の駐屯地で1%回復します。</p>
        {base?.fairies.map(f=><div className="raid-member" key={f.id}><b>{f.name}　HP {f.hp} / {f.max}</b>
            {f.hp<f.max && <Heals items={base.items} heal={s=>act(async()=>{
                const res=await axios.post(path+'/base/'+f.id,{revision:f.revision,code:s.code});setBase(res.data);
            })}/>}</div>)}
    </>;
}
type Rank={name:string;count:number;damage:number;mine:boolean};
function Ranking({target,village,max}:{target:Target;village:boolean;max:number}){
    const [rows,set]=useState<Rank[]>([]),[error,fail]=useState(''),[offset,page]=useState(0);
    useEffect(()=>{
        const c=new AbortController();
        axios.get(path+'/'+target.id+'/ranking',{params:{village:village?1:0,offset},headers:headers(target),signal:c.signal,loadingScope:false})
            .then(r=>set(r.data)).catch(e=>{if(!c.signal.aborted)fail(message(e));});
        return ()=>c.abort();
    },[offset,village,target]);
    return <div className="raid-guide">
        {error && <p role="alert">{error}</p>}
        <table><thead><tr><th>順位 · {village?'村名':'ユーザー'}</th><th>妖精</th><th>ダメージ</th><th>貢献率</th></tr></thead>
            <tbody>{rows.map((row,i)=><tr className={row.mine?'bg-amber-100 font-bold':''} key={i}><td>{offset+i+1}　{row.name}</td>
                <td>{row.count}体</td><td>{row.damage.toLocaleString()}</td><td>{contributionPercent(row.damage,max)}%</td></tr>)}</tbody></table>
        {!rows.length && <p>戦績はありません。</p>}
        {offset>0 && <button className="raid-btn" onClick={()=>page(offset-50)}>前へ</button>}
        {rows.length===50 && <button className="raid-btn" onClick={()=>page(offset+50)}>次へ</button>}
    </div>;
}
function DetailView({target,data,act}:{target:Target;data:Detail;act:Act}){
    const [tab,select]=useState(0);
    const {event:e,now,party,damage,draws,rewards}=data;
    const r=e.rules;
    const preview=now<e.starts_at;
    const won=!!e.ended_at && !e.hp;
    const xp=party.reduce((a,s)=>a+s.xp,0);
    // 成功分は再派遣もまとめて妖精ごとに端数処理する。
    const bonus=won?Array.from(new Set(party.map(s=>s.character_id))).reduce((sum,id)=>sum+Math.floor(party.filter(s=>s.character_id===id).reduce((n,s)=>n+s.xp,0)/5),0):0;
    const pct=contributionPercent(damage,r.hp);
    return <>
        <div className="raid-hero" style={{backgroundImage:'linear-gradient(90deg,#092540f7,rgba(14,36,60,.64) 44%,transparent 76%),url('+bossAssetUrl(r.code,'webp')+')'}}>
            <div>⌖ {r.area}　·　{preview?'出現予告':e.ended_at?won?'討伐成功':'時間切れ':'出現中'}</div>
            <h2>{Object.hasOwn(readings,r.name)?<ruby>{r.name}<rt>{readings[r.name]}</rt></ruby>:r.name}</h2>
            <div className="raid-meter"><b>HP</b><span>{e.hp.toLocaleString()} / {r.hp.toLocaleString()}</span></div>
            <div className="raid-track"><div style={{width:100*e.hp/r.hp+'%'}}/></div>
            <small>{preview?'出現 '+when(e.starts_at):e.ended_at?'終了 '+when(e.ended_at):e.next_at<=now?'戦闘結果を集計中…':'次回戦闘 '+when(e.next_at)}　·　{data.count}体参加</small>
        </div>
        <div className="raid-line"><span>{e.period/60}分ごと · {when(e.ends_at)}まで（日本時間）</span>
            <span>反撃 {r.counter}　狩猟 {r.hunt}%　採集 {r.gather}%　EXP {r.exp} / 撃</span></div>
        {/* 報酬表を閉じたままでも派遣前の効果が分かるようにし、過去の討伐には遡って表示しない。 */}
        {!e.ended_at && r.terrain_bonus_percent>0 && <p className="border-l-2 border-emerald-800/50 bg-emerald-800/5 px-2 py-1 text-sm text-emerald-900">
            所属村の地形ボーナス　<strong>攻撃力＋{r.terrain_bonus_percent}%</strong>・レア以上＋{r.terrain_bonus_percent}%
            <span className="ml-2 inline-block text-xs">{party.length?'初回派遣時に確定済み':'初回派遣時に確定'}</span>
        </p>}
        <Guide rules={r}/>
        {!preview && <>
            <div className="raid-tabs">{['報酬・戦績','個人ランキング','村別ランキング'].map((name,i)=>
                <button key={i} aria-pressed={tab===i} onClick={()=>select(i)}>{name}</button>)}</div>
            {tab>0?<Ranking key={tab} village={tab===2} max={r.hp} target={target}/>:<>
                <div className="raid-stats">
                    <span>累計ダメージ<b>{damage.toLocaleString()}</b></span>
                    <span>貢献率<b>{pct}%</b></span>
                    <span>貢献抽選<b>{e.ended_at && !won?0:draws}回</b></span>
                    <span>獲得EXP<b>{(xp+bonus).toLocaleString()}</b></span>
                </div>
                {!e.ended_at && <div className="raid-steps">{[1,3,7,15,25].map((n,i)=><span key={n} data-earned={draws>i}>{n}% · {i+1}回</span>)}</div>}
                {e.ended_at && <>
                    <h3>獲得アイテム <small>{rewards?.length?'倉庫にお届け済み':''}</small></h3>
                    {rewards===null?<p>報酬を集計中です。</p>:rewards.length===0?<p>獲得品はありません。</p>:<div className="raid-rewards">
                        {rewards.map((item,i)=><div key={i} className={'raid-drop '+item.rarity}>
                            <small>{pools[item.pool]} {item.character?party.find(s=>s.character_id===item.character)?.stats.name:''}</small>
                            <ItemArtwork item={{code:item.code, category:item.category ?? 'other'}}/>{item.name}
                        </div>)}
                    </div>}
                    <p>帰着時の通常EXP {xp}　討伐成功ボーナス ＋{bonus}</p>
                </>}
                {!!party.length && <h3>参加した妖精</h3>}
                {party.map(s=><Waiting key={[s.id,s.revision,e.next_at].join('-')} s={s} data={data} act={act}/>)}
                {!e.ended_at && <Deploy data={data} act={act} headers={headers(target)}/>}
            </>}
        </>}
    </>;
}

export default function BossBoard({target,refresh}:{target:Target;refresh:()=>Promise<void>}){
    const dialog=useRef<HTMLDialogElement>(null);
    const open=useBossBoard(s=>s.open);
    const [data,set]=useState<Detail>(),[error,fail]=useState(''),[busy,working]=useState(false);
    const pending=useRef<AbortController|null>(null);
    const load=useCallback(async(status=false)=>{
        if(!target.id)return;
        pending.current?.abort();
        const c=pending.current=new AbortController();
        try{
            const response=await axios.get<Detail>(path+'/'+target.id,{headers:headers(target),params:{status:status?1:0},signal:c.signal,loadingScope:false});
            if(!c.signal.aborted)set(prev=>({...prev,...response.data}));
        }catch(e){if(!c.signal.aborted)fail(message(e));}
    },[target]);
    useEffect(()=>{
        const el=dialog.current;el?.showModal();void load();
        return ()=>{pending.current?.abort();el?.close();};
    },[load]);
    useEffect(()=>{
        if(!data || busy || (data.event.ended_at && data.rewards && data.party.every(s=>s.settled_at)))return;
        // 回復する時だけ候補を再取得する。選択中の妖精と持ち込み品はそのまま保つ。
        const {delay,statusOnly}=nextBossPoll(data);
        const timer=window.setTimeout(()=>void load(statusOnly),delay);
        return ()=>clearTimeout(timer);
    },[data,busy,load]);
    const act:Act=async work=>{
        if(busy)return;working(true);fail('');
        try{await work();await refresh();}catch(e){fail(message(e));}
        finally{await load();working(false);}
    };
    const close=()=>{if(!busy)open(null);};
    // 詳細とチャットを重ねず、メインの討伐タブでこの開催だけを選ぶ。
    const showChat=()=>{
        close();
        window.dispatchEvent(new CustomEvent(OPEN_BOSS_CHAT,{detail:target.id}));
    };
    return <DismissibleDialog ref={dialog} aria-label="ボス討伐" onCancel={ev=>{ev.preventDefault();close();}}
        className="fixed inset-0 m-auto max-h-[95dvh] w-[min(99vw,45rem)] border-0 bg-transparent p-3 backdrop:bg-white/40 backdrop:backdrop-blur-[2px]">
        <PanelFrame scrollBody title={target.id?'ボス討伐':'討伐履歴・HP回復'} onClose={busy?undefined:close}
            // 討伐と同じマスでも通常の収穫を選べることを案内する。
            help={<PanelGuide topic="boss" related={['terrain', 'results']}/>}
            headerAction={target.id?<div className="flex shrink-0 gap-3 text-xs">
                {!!data?.party.length && <button className="underline" disabled={busy} onClick={showChat}>討伐チャット</button>}
                <button className="underline" disabled={busy} onClick={()=>open({id:0})}>履歴</button></div>:undefined}>
            <fieldset disabled={busy} className="raid-content">
                {error && <p className="text-red-800" role="alert">{error} <button className="underline" onClick={()=>{fail('');void load();}}>再読み込み</button></p>}
                {!target.id?<History act={act}/>:data?<DetailView data={data} target={target} act={act}/>:!error && '読み込み中…'}
            </fieldset>
        </PanelFrame>
    </DismissibleDialog>;
}
