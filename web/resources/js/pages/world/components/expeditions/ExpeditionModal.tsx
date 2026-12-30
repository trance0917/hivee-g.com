import DismissibleDialog from '@/components/DismissibleDialog';
import PanelGuide from '../guides/PanelGuide';
import {useEffect,useId,useRef,useState} from 'react';
import axios from 'axios';
import PanelFrame from '../panels/PanelFrame';
import {useBossBoard} from '../bosses/state';
import ExpeditionJournal from './ExpeditionJournal';
import JournalIcon from './JournalIcon';
import ExpeditionForm,{Contributions,SharedEffects} from './ExpeditionForm';
import {duration,phase,type ExpeditionScreen,type Trip} from './types';
import './expeditions.css';

type Props = {onBag:(id:number)=>void; onShowFairy:(id:number)=>void; screen:ExpeditionScreen; trips:Trip[]; offset:number; error:string; open:(s:ExpeditionScreen)=>void; close:()=>void; refresh:()=>Promise<void>; markRead:(id:number, characterIds:number[])=>Promise<void>; unreadCount:number; hasOlderResults:boolean};
export default function ExpeditionModal({onBag,onShowFairy,screen,trips,offset,error,open,close,refresh,markRead,unreadCount,hasOlderResults}:Props) {
    const dialog = useRef<HTMLDialogElement>(null);
    const scope=useId();
    const [busy,setBusy]=useState(false);
    const [cancelMember,setCancelMember]=useState<{tripId:number; fairyId:number}|null>(null);
    const [failure,setFailure]=useState('');
    useEffect(()=>{setCancelMember(null);setFailure('');},[screen]);
    const [now,setNow]=useState(Date.now);
    useEffect(()=>{const d=dialog.current; d?.showModal(); return ()=>d?.close();},[]);
    useEffect(()=>{const timer=window.setInterval(()=>setNow(Date.now()),500);return ()=>clearInterval(timer);},[]);
    const trip=screen.kind==='trip'?trips.find(t=>t.id===screen.id):undefined;
    const group=screen.kind==='form' && (screen.join || screen.edit) ? trips.find(t=>t.id===(screen.join??screen.edit)):undefined;
    // 閲覧中の募集が一覧から消えた場合だけ、途中出発と解散をサーバーに確認する。
    const missingId = screen.kind === 'form' && !group ? (screen.join ?? screen.edit) : undefined;
    const [outcome, setOutcome] = useState<{id: number; state: string} | null>(null);
    useEffect(() => {
        if (!missingId) return;
        const controller = new AbortController();
        axios.get('/api/expeditions/'+missingId+'/state', {signal: controller.signal, loadingScope: false})
            .then(({data}) => setOutcome({id: missingId, state: data.state}))
            .catch(() => { if (!controller.signal.aborted) setOutcome({id: missingId, state: 'unknown'}); });
        return () => controller.abort();
    }, [missingId]);
    const formState = group?.state ?? (outcome?.id === missingId ? outcome?.state : undefined);
    const hostEditing = screen.kind === 'form' && screen.edit && (group?.mode === 'solo' || group?.members.some(m => m.id === screen.fairy && m.host));
    const closedMessage = !formState ? '遠征の状態を確認しています。'
        : formState === 'cancelled' ? 'この遠征は取り消されました。'
        : ['outbound','harvesting','returning','done'].includes(formState) ? (hostEditing ? '遠征を開始しています。' : '遠征が開始されました。')
        : 'この募集は終了しました。';
    const list=screen.kind==='board'?trips.filter(t=>screen.target?t.target===screen.target && t.recruiting:t.members.some(m=>m.mine)):[];
    async function leave(t:Trip,id:number) {
        if (busy) return;
        setBusy(true);setFailure('');
        try {await axios.delete('/api/expeditions/'+t.id+'/members/'+id,{loadingScope:scope});await refresh();setCancelMember(null);open({kind:'board',tab:'active'});}
        catch(e){setFailure(axios.isAxiosError(e)?e.response?.data.message??'取消できませんでした。':'取消できませんでした。');}
        finally {setBusy(false);}
    }
    const journal=screen.kind==='board' && !screen.target;
    const cancelling=trip?.can_cancel && trip.id === cancelMember?.tripId ? trip.members.find(m=>m.mine && m.id === cancelMember.fairyId) : undefined;
    const title=screen.kind==='form'?(screen.edit?'持ち込み品を変更':screen.join?'合同収穫に参加':'収穫遠征'):screen.kind==='board'?(screen.target?'合同収穫の募集':'遠征手帳'):'遠征の詳細';
    return <DismissibleDialog ref={dialog} aria-label={title} onCancel={e=>{e.preventDefault();if(!busy)close();}}
        className="pointer-events-auto fixed inset-0 m-auto w-[min(96vw,40rem)] max-h-[95dvh] border-0 bg-transparent p-4 backdrop:bg-white/45 backdrop:backdrop-blur-[2px]">
        {/* 参加履歴と駐屯中の回復だけを手帳に置き、未発見のボスは並べない。 */}
        {/* 募集・持ち込み・帰着の各場面で、読み始める質問を切り替える。 */}
        <PanelFrame scrollBody title={title}
            help={journal || screen.kind === 'trip' && !trip?.recruiting
                ? <PanelGuide topic="results" related={['storage', 'offering', 'travel']}/>
                : screen.kind === 'form' && !screen.join
                    ? <PanelGuide topic="supplies" related={['group', 'travel', 'results', 'mastery']}/>
                    : <PanelGuide topic="group" related={['supplies', 'results']}/>}
            headerAction={journal?<button type="button" className="text-xs underline" onClick={()=>{close();useBossBoard.getState().open({id:0});}}>討伐履歴・HP回復</button>:undefined} heading={journal ? <span className="journal-heading"><JournalIcon/>遠征手帳</span> : undefined} loadingScope={scope} onClose={busy?undefined:close}><div className="space-y-3 px-3 py-4 text-sm">
        {screen.kind==='form' && ((screen.join && !group?.recruiting || screen.edit && !group?.can_cancel) ? <p role="status">{closedMessage}</p> :
            <ExpeditionForm editing={!!screen.edit} key={[screen.hex,screen.join,screen.edit,screen.fairy].join(':')} hex={screen.hex} group={group} initialFairy={screen.fairy} scope={scope} setBusy={setBusy} refresh={refresh}
                onBooked={async (id,fairy)=>{await refresh();if (fairy !== undefined && !screen.edit) onShowFairy(fairy); else open({kind:'trip',id});}}/>)}
        {screen.kind==='board' && journal && <ExpeditionJournal key={screen.resultId ?? 'journal'} trips={trips} now={now+offset} unreadCount={unreadCount} hasOlder={hasOlderResults}
            initialTab={screen.tab} initialResult={screen.resultId} markRead={markRead} onBag={onBag} onTrip={id=>open({kind:'trip',id})}/>}
        {screen.kind==='board' && screen.target && <>{list.map(t=><button className="exp-choice block w-full text-left" key={t.id} onClick={()=>open({kind:'trip',id:t.id,fromTarget:screen.target})}>
            <small>{phase[t.state]} ・ {t.members.length}/3体　主催到着 {t.harvest_at && new Date(t.harvest_at).toLocaleTimeString('ja-JP')}</small><strong className="block">{t.title || t.destination+'で収穫'}</strong></button>)}
            {!list.length && <p>{screen.target?'この狩場で募集中の遠征はありません。':'参加した遠征はありません。'}</p>}</>}
        {trip && <><button className="underline" onClick={()=>open({kind:'board',target:screen.kind==='trip'?screen.fromTarget:undefined,tab:'active'})}>‹ 一覧に戻る</button>
            <h3 className="text-lg font-semibold">{trip.title || trip.destination+'で収穫'}</h3>
            <p>収穫先　{trip.destination}</p>
            {trip.mode==='group' && trip.harvest_at && <p>{trip.members.length === 3 ? '全員集合・収穫開始' : '主催到着予定'}　{new Date(trip.harvest_at).toLocaleTimeString('ja-JP')}　{trip.members.length}/3体</p>}
            <div className="flex justify-between rounded bg-emerald-50 p-2"><strong>{phase[trip.state]}</strong>
            {trip.next_at && <span>残り {duration(Math.max(0, Math.ceil((Date.parse(trip.next_at)-now-offset)/1000)))}</span>}</div>
            <Contributions trip={trip}/><SharedEffects companions={trip.members.length-1} group={trip.mode === 'group'} items={trip.members.flatMap(m=>m.supplies)}/>
            {trip.recruiting && <button className="world-primary-button w-full" onClick={()=>open({kind:'form',hex:trip.target,join:trip.id})}>参加する妖精を選ぶ</button>}
            {trip.can_cancel && !cancelling && <div className="flex flex-wrap gap-2">{trip.members.filter(m=>m.mine).map(m=><button className="exp-choice" key={'edit'+m.id} onClick={()=>open({kind:'form',hex:trip.target,edit:trip.id,fairy:m.id})}>{m.name}の持ち込み品を変更</button>)}
            {trip.members.filter(m=>m.mine).map(m=><button className="exp-choice" disabled={busy} key={m.id} onClick={()=>setCancelMember({tripId:trip.id,fairyId:m.id})}>
                {m.host?'遠征を取り消す':m.name+'の参加を取り消す'}</button>)}</div>}
            {cancelling && <div className="rounded border border-red-500 bg-red-50 p-3" role="group" aria-labelledby="expedition-cancel-question">
                <strong id="expedition-cancel-question" className="text-red-900">{cancelling.host ? '遠征を取り消しますか？' : cancelling.name+'の参加を取り消しますか？'}</strong>
                <p className="my-2">{cancelling.host ? '遠征を取り消し、取り置いた持ち込み品をすべて戻します。' : cancelling.name+'の参加を取り消し、この妖精の持ち込み品を戻します。'}</p>
                <div className="flex gap-2">
                    <button type="button" disabled={busy} className="rounded border border-red-800 bg-red-700 px-3 py-1.5 text-white hover:bg-red-800 disabled:opacity-45" onClick={()=>leave(trip,cancelling.id)}>中止する</button>
                    <button autoFocus type="button" disabled={busy} className="exp-choice" onClick={()=>setCancelMember(null)}>戻る</button>
                </div>
            </div>}
            {trip.members.some(m => m.mine && m.rewards !== undefined) && <button className="exp-choice" onClick={()=>open({kind:'board',tab:'results',resultId:trip.id})}>収穫結果を見る</button>}</>}
        {screen.kind==='trip' && !trip && <p>遠征の情報を更新しました。一覧から確認してください。</p>}
        {(failure||error) && <p role="alert" className="text-red-700">{failure||error} <button className="underline" onClick={refresh}>再読込</button></p>}
        </div></PanelFrame></DismissibleDialog>;
}
