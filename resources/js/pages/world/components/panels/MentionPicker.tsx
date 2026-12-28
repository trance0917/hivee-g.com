import axios from 'axios';
import {useEffect, useState} from 'react';
import {ChatPortrait} from './ChatHud';

export type Villager = {id:number; name:string; avatar_url?:string|null};
type Page = {data:Villager[]; next_cursor:string|null};

// 直近の発言者に限らず、村民一覧からも呼びかけられる。送信時に所属を再確認する。
export function MentionPicker({hex,owner,select,close}:{
    hex:string; owner:number; select:(person:Villager)=>void; close:()=>void;
}) {
    const [members,setMembers] = useState<Villager[]>([]);
    const [cursor,setCursor] = useState<string|null>(null);
    const [next,setNext] = useState<string|null>(null);
    const [retry,setRetry] = useState(0);
    const [failed,setFailed] = useState(false);
    const [loading,setLoading] = useState(true);
    useEffect(()=>{
        const controller = new AbortController();
        setLoading(true);
        setFailed(false);
        axios.get<Page>(`/api/villages/${hex}/residents`,{params:{cursor}, signal:controller.signal, loadingScope:false})
            .then(({data})=>{
                if (controller.signal.aborted) return;
                const others = data.data.filter(m=>m.id!==owner);
                setMembers(prev=>cursor ? [...prev,...others.filter(m=>!prev.some(p=>p.id===m.id))] : others);
                setNext(data.next_cursor);
            }).catch(()=>{ if (!controller.signal.aborted) setFailed(true); })
            .finally(()=>{ if (!controller.signal.aborted) setLoading(false); });
        return ()=>controller.abort();
    },[hex,owner,cursor,retry]);

    return <>
        <div className="flex items-center justify-between gap-2 px-3 text-xs">
            <strong>呼びかける相手を選択（村民全員に公開）</strong>
            <button type="button" className="min-h-10 shrink-0 underline" onClick={close}>戻る</button>
        </div>
        <div className="chat-timeline">
            {members.map(member=><button type="button" key={member.id} onClick={()=>select(member)}
                className="flex min-h-11 w-full items-center gap-2 border-b border-amber-900/15 text-left">
                <ChatPortrait name={member.name} url={member.avatar_url}/>
                <span className="min-w-0 truncate">{member.name}</span><small>#{member.id}</small>
            </button>)}
            {loading ? <p role="status">村民を確認中…</p> : failed ?
                <p role="alert">取得できませんでした。<button type="button" className="underline" onClick={()=>setRetry(n=>n+1)}>再試行</button></p>
                : next ? <button type="button" className="min-h-11 underline" onClick={()=>setCursor(next)}>もっと見る</button>
                : !members.length && <p>ほかの村民はまだいません。</p>}
        </div>
    </>;
}
