import {useEffect,useId,useRef,useState} from 'react';
import axios from 'axios';
import PanelFrame from '../panels/PanelFrame';
import {ItemImage,rarities} from '../panels/VillageHarvestItems';
import ExpeditionForm,{Contributions,SharedEffects} from './ExpeditionForm';
import {duration,phase,type ExpeditionScreen,type Trip} from './types';
import './expeditions.css';

type Props = {screen:ExpeditionScreen; trips:Trip[]; offset:number; error:string; open:(s:ExpeditionScreen)=>void; close:()=>void; refresh:()=>Promise<void>};
export default function ExpeditionModal({screen,trips,offset,error,open,close,refresh}:Props) {
    const dialog = useRef<HTMLDialogElement>(null);
    const scope=useId();
    const [busy,setBusy]=useState(false);
    const [failure,setFailure]=useState('');
    const [now,setNow]=useState(Date.now);
    useEffect(()=>{const d=dialog.current; d?.showModal(); return ()=>d?.close();},[]);
    useEffect(()=>{const timer=window.setInterval(()=>setNow(Date.now()),500);return ()=>clearInterval(timer);},[]);
    const trip=screen.kind==='trip'?trips.find(t=>t.id===screen.id):undefined;
    const group=screen.kind==='form' && (screen.join || screen.edit) ? trips.find(t=>t.id===(screen.join??screen.edit)):undefined;
    const list=screen.kind==='board'?trips.filter(t=>screen.origin?t.origin===screen.origin && t.recruiting:t.members.some(m=>m.mine)):[];
    async function leave(t:Trip,id:number) {
        setBusy(true);setFailure('');
        try {await axios.delete('/api/expeditions/'+t.id+'/members/'+id,{loadingScope:scope});await refresh();open({kind:'board'});}
        catch(e){setFailure(axios.isAxiosError(e)?e.response?.data.message??'取消できませんでした。':'取消できませんでした。');}
        finally {setBusy(false);}
    }
    const title=screen.kind==='form'?(screen.edit?'持ち込み品を変更':screen.join?'合同収穫に参加':'収穫遠征'):screen.kind==='board'?(screen.origin?'合同収穫の募集':'遠征状況'):'遠征の詳細';
    return <dialog ref={dialog} aria-label={title} onCancel={e=>{e.preventDefault();if(!busy)close();}}
        className="pointer-events-auto fixed inset-0 m-auto w-[min(96vw,40rem)] max-h-[95dvh] overflow-y-auto border-0 bg-transparent p-4 backdrop:bg-white/45 backdrop:backdrop-blur-[2px]">
        <PanelFrame title={title} loadingScope={scope} onClose={busy?undefined:close}><div className="space-y-3 px-3 py-4 text-sm">
        {screen.kind==='form' && ((screen.join && !group?.recruiting || screen.edit && group?.state!=='waiting') ? <p>この募集は終了しました。</p> :
            <ExpeditionForm editing={!!screen.edit} key={[screen.hex,screen.join,screen.edit,screen.fairy].join(':')} hex={screen.hex} group={group} initialFairy={screen.fairy} scope={scope} setBusy={setBusy}
                onBooked={async id=>{await refresh();open({kind:'trip',id});}}/>)}
        {screen.kind==='board' && <>{list.map(t=><button className="exp-choice block w-full text-left" key={t.id} onClick={()=>open({kind:'trip',id:t.id})}>
            <small>{phase[t.state]} ・ {t.members.length}体</small><strong className="block">{t.title || t.destination+'で収穫'}</strong></button>)}
            {!list.length && <p>{screen.origin?'この駐屯地で募集中の遠征はありません。':'参加した遠征はありません。'}</p>}</>}
        {trip && <><button className="underline" onClick={()=>open({kind:'board',origin:trip.recruiting?trip.origin:undefined})}>‹ 一覧に戻る</button>
            <h3 className="text-lg font-semibold">{trip.title || trip.destination+'で収穫'}</h3>
            <p>収穫先　{trip.destination}</p>
            <div className="flex justify-between rounded bg-emerald-50 p-2"><strong>{phase[trip.state]}</strong>
            {trip.next_at && <span>残り {duration(Math.max(0,Math.ceil((Date.parse(trip.next_at)-now-offset)/1000)))}</span>}</div>
            <Contributions trip={trip}/><SharedEffects items={trip.members.flatMap(m=>m.supplies)}/>
            {trip.recruiting && <button className="world-primary-button w-full" onClick={()=>open({kind:'form',hex:trip.target,join:trip.id})}>参加する妖精を選ぶ</button>}
            {trip.state==='waiting' && trip.members.filter(m=>m.mine).map(m=><button className="exp-choice" key={'edit'+m.id} onClick={()=>open({kind:'form',hex:trip.target,edit:trip.id,fairy:m.id})}>{m.name}の持ち込み品を変更</button>)}
            {trip.state==='waiting' && trip.members.filter(m=>m.mine).map(m=><button className="exp-choice" disabled={busy} key={m.id} onClick={()=>leave(trip,m.id)}>
                {m.host?'遠征を取り消す':m.name+'の参加を取り消す'}</button>)}
            {trip.state==='done' && <section><h3 className="mb-2 font-bold">収穫結果</h3>
                <ul className="grid grid-cols-[repeat(auto-fill,minmax(7.5rem,1fr))] gap-2">
                {trip.members.flatMap(m=>(m.rewards??[]).flatMap((r,i)=>Array.from({length:r.quantity},(_,unit)=>
                    <li key={[m.id,i,unit].join('-')} className={'rounded border p-2 text-center '+rarities[r.rarity].frame}>
                        <div className="mx-auto size-12"><ItemImage item={{...r,category_code:r.category,source:r.village_bonus?'village':'terrain',specialty:null}}/></div>
                        <strong>{r.name}</strong><small className="block">{rarities[r.rarity].label}</small></li>)))}</ul>
                <p className="mt-2">獲得EXP　{trip.members.filter(m=>m.mine).map(m=>m.name+' ＋'+m.exp).join(' ／ ')}</p></section>}</>}
        {screen.kind==='trip' && !trip && <p>遠征の情報を更新しました。一覧から確認してください。</p>}
        {(failure||error) && <p role="alert" className="text-red-700">{failure||error} <button className="underline" onClick={refresh}>再読込</button></p>}
        </div></PanelFrame></dialog>;
}
