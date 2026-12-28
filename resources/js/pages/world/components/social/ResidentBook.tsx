import axios from 'axios';
import {useEffect,useRef,useState,type FormEvent} from 'react';
import SocialDialog from './SocialDialog';
import {PROFILE_MESSAGE} from './worldSocial';
import {useWorldMapController} from '../../context/WorldMapContext';
import {chatError} from '../panels/chatError';
import {CHAT_MESSAGE_LIMIT,chatMessageLength} from '../panels/chatComposer';
import ResidentFairies,{type PublicFairy} from './ResidentFairies';
import ResidentGroundMap from './ResidentGroundMap';
import Avatar, {type Member} from './ResidentAvatar';
import ResidentActions, {ReportDialog} from './ResidentActions';
import type {ReportTarget} from './userModeration';

type Counts = {following:number;followers:number;is_following:boolean};
type Profile = Member & Counts & {
    bio: string | null;
    village:{name:string;hex_id:string;can_station:boolean}|null; visited:number;mastery:number;mastered:number;contribution:number;
    loot:Record<'rare'|'super_rare'|'epic',number>;fairies:PublicFairy[];
};
const fmt = new Intl.NumberFormat('ja-JP');
const grades = {rare:'レア', super_rare:'スーパーレア', epic:'エピック'} as const;
export default function ResidentBook({id,viewer,onUser,close,onEditProfile,reportTarget}:{
    id:number;viewer:number;onUser:(id:number)=>void;close:()=>void;onEditProfile:()=>void;reportTarget?:ReportTarget;
}) {
    const [profile,setProfile]=useState<Profile|null>(null);
    const [showGrounds, setShowGrounds] = useState(false);
    const [reporting, setReporting] = useState(false);
    const [tab,setTab]=useState<'following'|'followers'>('following');
    const [members,setMembers]=useState<Member[]>([]);
    const [hasMore,setHasMore]=useState(false);
    const [refresh,setRefresh]=useState(0);
    const [reload,setReload]=useState(0);
    const [message,setMessage]=useState('');
    const [status,setStatus]=useState('');
    const [error,setError]=useState('');
    const [listBusy,setListBusy]=useState(false);
    const [busy,setBusy]=useState(false);
    const saving=useRef(false);
    const page=useRef<AbortController|null>(null);
    const {visitVillage,ready}=useWorldMapController();
    const url='/api/world/users/'+id;
    useEffect(()=>{
        const controller=new AbortController();
        axios.get<Profile>(url,{signal:controller.signal,loadingScope:false}).then(({data})=>setProfile(data))
            .catch(()=>{if (!controller.signal.aborted) setError('この村民の手帳を開けませんでした。');});
        return ()=>controller.abort();
    },[url,reload]);
    async function fetchPage(before?:number) {
        page.current?.abort();
        const controller=new AbortController(); page.current=controller;
        setListBusy(true);
        try {
            const {data}=await axios.get<{members:Member[];has_more:boolean}>(url+'/connections',{
                params:{list:tab,before},signal:controller.signal,loadingScope:false,
            });
            if(controller.signal.aborted) return;
            setMembers(old=>before ? [...old,...data.members] : data.members);setHasMore(data.has_more);
        } catch {if(!controller.signal.aborted)setError('一覧を取得できませんでした。');}
        finally {if(!controller.signal.aborted)setListBusy(false);}
    }
    useEffect(()=>{
        setMembers([]);setHasMore(false);void fetchPage();
        return ()=>page.current?.abort();
    },[url,tab,refresh]);
    async function follow() {
        if (!profile || id===viewer || saving.current) return;
        saving.current=true;setBusy(true);setError('');
        try {
            const {data}=await axios.request<Counts>({method:profile.is_following?'delete':'put',url:url+'/follow',loadingScope:false});
            setProfile({...profile,...data});setRefresh(n=>n+1);
        } catch {setError('フォロー状態を更新できませんでした。');}
        finally {saving.current=false;setBusy(false);}
    }
    async function send(event:FormEvent) {
        event.preventDefault();
        const text=message.trim();
        if (!profile?.text_id || id===viewer || !text || chatMessageLength(text)>CHAT_MESSAGE_LIMIT || saving.current) return;
        saving.current=true;setBusy(true);setError('');
        try {
            const {data}=await axios.post('/api/chat/send',{type:'direct',message:text,recipient_user_id:id,recipient_text_id:profile.text_id},{loadingScope:false});
            window.dispatchEvent(new CustomEvent(PROFILE_MESSAGE,{detail:data.message}));
            setMessage('');setStatus('個人チャットを送りました。');
        } catch(e) {setError(chatError(e));}
        finally {saving.current=false;setBusy(false);}
    }
    // 自分の手帳には編集だけを表示し、他の村民は本人の情報を取得してから操作を許可する。
    const other = id !== viewer && profile?.id === id ? profile : null;
    return <><SocialDialog title="村民手帳" close={close} headerAction={id === viewer ?
        <button type="button" onClick={() => { close(); onEditProfile(); }}
            className="mr-7 shrink-0 px-2 py-1 text-[11px] text-stone-600 underline underline-offset-2 hover:text-amber-950">プロフィールを変更</button>
        : other && <ResidentActions viewer={viewer} id={other.id} report={() => setReporting(true)}/>}>
        {profile ? <>
            <header className="flex flex-wrap items-center gap-3 border-b border-amber-200 pb-3"><Avatar person={profile} size="size-13.5"/>
                <div><strong className="text-xl">{profile.name}</strong><p className="text-xs text-stone-600">{profile.text_id && '@'+profile.text_id}</p></div>
                {id!==viewer && <button disabled={busy} aria-pressed={profile.is_following} onClick={follow}
                    className="rounded border border-green-800 bg-[#44614b] px-3 py-1 text-white aria-pressed:bg-transparent aria-pressed:text-green-900">
                    {profile.is_following?'フォロー中':'フォローする'}
                </button>}
                {profile.village && <div className="ml-auto"><small>所属村</small><p className="flex items-center gap-1">{profile.village.name}
                    <button type="button" disabled={!ready} aria-label="所属村を地図で見る" title="所属村を地図で見る"
                        className="inline-grid size-7 shrink-0 place-items-center rounded border leading-none hover:bg-amber-50"
                        onClick={()=>{const village = profile.village; if (village) { close(); visitVillage(village.hex_id, village.can_station); }}}>⌖</button>
                </p></div>}
                {/* 自己紹介は改行を保ったままテキストとして表示し、未設定なら余白も残さない。 */}
                {profile.bio && <p aria-label="自己紹介" className="w-full min-w-0 whitespace-pre-wrap text-sm leading-relaxed text-stone-700 [overflow-wrap:anywhere]">{profile.bio}</p>}
            </header>
            <div className="my-3 grid gap-4 sm:grid-cols-[1fr_36%]"><div className="space-y-4">
                <section>
                    <div className="flex items-center gap-1.5">
                        <h3 className="font-semibold">探索実績</h3>
                        <button type="button" aria-label="狩場を地図で見る" title="狩場を地図で見る" aria-haspopup="dialog"
                            className="grid size-8 place-items-center rounded-md border border-amber-900/20 bg-amber-50/60 text-[#715333] hover:bg-amber-100 focus-visible:outline-2 focus-visible:outline-amber-700 pointer-coarse:size-10"
                            onClick={() => setShowGrounds(true)}>
                            <svg aria-hidden="true" className="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round">
                                <path d="m2 5 7-3 6 3 7-3v17l-7 3-6-3-7 3Z" fill="#fff6da"/>
                                <path d="M9 2v17m6-14v17" opacity=".6"/>
                                <path d="M5 14c0-4 5-6 9-2" strokeDasharray="1.5 2"/>
                                <circle cx="17" cy="12" r="2.6" fill="#409392" stroke="#235e60"/>
                            </svg>
                        </button>
                    </div>
                    {/* 3項目の間だけ文字色を引き継がず、外枠より淡い線で区切る。 */}
                    <dl className="mt-1 grid grid-cols-3 divide-x divide-stone-300/55 rounded border border-stone-300 text-center">
                    {([['訪れた狩場',profile.visited,'か所'],['総熟練度',profile.mastery,'pt'],['極めた狩場',profile.mastered,'か所']] as const).map(([label,n,unit])=><div key={label} className="py-2"><dt className="text-xs">{label}</dt><dd><b className="text-xl">{fmt.format(n)}</b> {unit}</dd></div>)}
                </dl><p className="mt-2 flex justify-between text-xs text-green-900">精霊樹への熟練度貢献 <b>{fmt.format(profile.contribution)} pt</b></p></section>
                <section><h3 className="font-semibold">収穫の記録</h3><dl className="mt-1 grid grid-cols-3 gap-1 text-center">
                    {(Object.keys(grades) as (keyof typeof grades)[]).map((key,i)=><div key={key} className={'rounded border py-2 '+['border-sky-200 bg-sky-50','border-purple-200 bg-purple-50','border-amber-200 bg-amber-50'][i]}><dt className="text-xs">{grades[key]}</dt><dd><b className="text-lg">{fmt.format(profile.loot[key])}</b> 個</dd></div>)}
                </dl></section>
                <section><div className="flex gap-4 border-b border-amber-200">
                    {(['following','followers'] as const).map(key=><button className="py-1 aria-pressed:border-b-2 aria-pressed:border-green-800" key={key} aria-pressed={tab===key} onClick={()=>setTab(key)}>{key==='following'?'フォロー':'フォロワー'} {fmt.format(profile[key])}</button>)}</div>
                    <div className="my-2 flex flex-wrap gap-2">{members.map(u=><button key={u.id} onClick={()=>onUser(u.id)} className="flex items-center gap-1 rounded hover:bg-amber-50"><Avatar person={u}/>{u.name}</button>)}</div>
                    {!listBusy && !members.length && <small>{tab==='following'?'まだフォローしていません。':'フォロワーはまだいません。'}</small>}
                    {hasMore && <button disabled={listBusy} className="underline" onClick={()=>void fetchPage(members.at(-1)?.id)}>もっと見る</button>}
                </section></div>
                <ResidentFairies fairies={profile.fairies}/>
            </div>
            {id!==viewer && profile.text_id && <form onSubmit={send} className="border-t border-amber-200 pt-2">
                <label className="block text-xs" htmlFor="resident-chat">{profile.name}（@{profile.text_id}）に個人チャット</label>
                <div className="mt-1 flex gap-2"><input id="resident-chat" value={message} disabled={busy} onChange={e=>{setMessage(e.target.value);setStatus('');}} placeholder="メッセージを入力" className="min-w-0 flex-1 rounded border bg-white/75 px-2 py-1"/>
                <button disabled={busy || !message.trim() || chatMessageLength(message)>CHAT_MESSAGE_LIMIT} className="rounded bg-[#705a39] px-3 text-white disabled:opacity-50">送信</button></div>
                <p role="status" className="mt-[5px] text-[12px] font-bold text-green-700 empty:mt-0">{status}</p></form>}
        </> : !error && <p>読み込み中…</p>}
        {error && <p role="alert">{error} <button className="underline" onClick={()=>{setError('');setReload(n=>n+1);setRefresh(n=>n+1);}}>再読み込み</button></p>}
    </SocialDialog>
        {/* 手帳のスクロール位置や入力中の個人チャットを残して、閲覧中の村民の地図を重ねる。 */}
        {/* 閲覧者や対象者が変わったとき、個人のGPS地図を次の手帳に残さない。 */}
        {showGrounds && profile && <ResidentGroundMap key={viewer + '/' + id} id={id} own={id === viewer} name={profile.name} close={() => setShowGrounds(false)}/>}
        {reporting && other && <ReportDialog viewer={viewer} person={other} target={reportTarget} close={() => setReporting(false)}/>}
    </>;
}
