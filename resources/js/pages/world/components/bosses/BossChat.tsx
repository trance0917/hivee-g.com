import {useEffect,useState,useRef} from 'react';
import axios from 'axios';
import {path,when,message} from './state';
import PanelFrame from '../panels/PanelFrame';
import {useWorldSocial} from '../social/worldSocial';
import {useUserModeration} from '../social/userModeration';

type Line={id:number;user_id:number|null;body:string;name:string|null;sent_at:number};
type Room={lines:Line[];until:number|null;next:number|null};
// 通常チャットとは独立。部屋を開いている間だけ差分取得し、閉室時には既存の本文も隠す。
export function BossChat({id,name,close}:{id:number;name:string;close:()=>void}){
    const {openProfile}=useWorldSocial();
    const {ownerId,ready,muted}=useUserModeration();
    const [room,setRoom]=useState<Room>(),[body,setBody]=useState(''),[error,fail]=useState(''),[closed,end]=useState(false),[sending,send]=useState(false);
    const [older,more]=useState(false);
    const list=useRef<HTMLDivElement>(null),after=useRef(0);
    const url=path+'/'+id+'/chat';
    function merge(data:Room,before=false){
        after.current=Math.max(after.current,...data.lines.map(l=>l.id));
        const el=list.current;
        const scroll=!before && el && el.scrollTop+el.clientHeight>=el.scrollHeight-30;
        if(before || !room && !after.current)more(data.lines.length===60);
        setRoom(old=>({...data,lines:Array.from(new Map([...(old?.lines??[]),...data.lines].map(l=>[l.id,l])).values()).sort((a,b)=>a.id-b.id)}));
        if(scroll)requestAnimationFrame(()=>{el.scrollTop=el.scrollHeight;});
        fail('');
    }
    function problem(e:unknown){
        if(axios.isAxiosError(e) && [403,410].includes(e.response?.status??0))end(true);
        else if(!axios.isCancel(e))fail(message(e));
    }
    useEffect(()=>{
        if(closed)return;
        const controller=new AbortController();
        let reading=false;
        const refresh=async()=>{
            if(reading || document.hidden)return;
            reading=true;
            try{
                const first=!after.current;
                const {data}=await axios.get<Room>(url,{params:{after:after.current},signal:controller.signal,loadingScope:false});
                if(first)more(data.lines.length===60);
                merge(data);
            }catch(e){problem(e);}finally{reading=false;}
        };
        void refresh();
        const timer=setInterval(refresh,5000);
        return ()=>{controller.abort();clearInterval(timer);};
    },[url,closed]);
    useEffect(()=>{
        if(!room?.until)return;
        const timer=setTimeout(()=>end(true),Math.max(0,room.until*1000-Date.now()));
        return ()=>clearTimeout(timer);
    },[room?.until]);
    return <aside className="fixed bottom-5 right-4 z-50 w-[min(23rem,92vw)] bg-amber-50 shadow-xl" aria-label="討伐チャット">
        <PanelFrame title={name+' · 討伐チャット'} onClose={close}>
            {closed?<p className="p-3">閉室しました。</p>:<div className="p-2 text-sm">
                <small>{room?.until?when(room.until)+'（日本時間）まで利用できます':room?.next?'次回戦闘 '+when(room.next):'読み込み中…'}</small>
                <div className="my-2 h-[min(28dvh,14rem)] space-y-1 overflow-y-auto break-all" ref={list}>
                    {older && <button className="underline" onClick={()=>axios.get(url,{params:{before:room?.lines[0]?.id}}).then(r=>merge(r.data,true)).catch(problem)}>前の発言</button>}
                    {/* 取得済みの行にも即座に反映する。討伐のシステム発言には手帳を付けない。 */}
                    {room?.lines.map(line=>{
                        const author=line.user_id;
                        if(author==null)return <p key={line.id} className="text-amber-800">{line.body}</p>;
                        if(!ready || muted.has(author))return null;
                        return <p key={line.id}>
                            <button type="button" className="font-bold hover:underline" aria-label={(line.name || '村民')+'の村民手帳を開く'}
                                onClick={()=>openProfile(author, author===ownerId ? undefined : {source:'boss',message_id:line.id})}>
                                {line.name || '村民'}
                            </button> {line.body}
                        </p>;
                    })}
                </div>
                <form className="flex gap-1" onSubmit={async e=>{
                    e.preventDefault();if(sending||!body.trim())return;send(true);
                    // 送信と再取得が重なっても直前の発言から順番に取り込む。
                    try{const r=await axios.post<Room>(url,{body,after:after.current});merge(r.data);setBody('');}catch(e){problem(e);}finally{send(false);}
                }}>
                    <input className="min-w-0 grow rounded border border-amber-900/30 bg-white p-2" disabled={sending} placeholder="討伐メンバーに送信" value={body} maxLength={100} onChange={e=>setBody(e.target.value)}/>
                    <button className="raid-btn" disabled={!body.trim()||sending}>送信</button>
                </form>
                {error && <small role="alert">{error}</small>}
            </div>}
        </PanelFrame>
    </aside>;
}
