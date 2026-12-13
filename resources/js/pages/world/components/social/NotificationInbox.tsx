import axios from 'axios';
import {useCallback,useEffect,useRef,useState} from 'react';
import SocialDialog from './SocialDialog';
import type {Notice} from './worldSocial';

export default function NotificationInbox({newest,unread,read,readAll,open,close,error}: {
    newest:Notice|null;read:(ids:number[])=>Promise<void>;open:(notice:Notice)=>void;close:()=>void;error:string;
    unread:number;readAll:()=>Promise<string>;
}) {
    const [rows,setRows] = useState<Notice[]>([]);
    const [more,setMore] = useState(false);
    const [loading,setLoading] = useState(false);
    const [failure,setFailure] = useState('');
    const [markingAll, setMarkingAll] = useState(false);
    const [bulkError, setBulkError] = useState('');
    const lastLiveId = useRef(newest?.id);
    const request = useRef<AbortController|null>(null);
    const load = useCallback(async (before?:number) => {
        request.current?.abort();
        const controller = new AbortController();
        request.current = controller;
        setLoading(true);setFailure('');
        try {
            const {data} = await axios.get<{notices:Notice[];has_more:boolean}>('/api/world/notifications',{
                params:{before},signal:controller.signal,loadingScope:false,
            });
            if (controller.signal.aborted) return;
            setRows(previous => {
                const all = new Map(previous.map(row => [row.id, row]));
                for (const row of data.notices) all.set(row.id, row);
                return [...all.values()].sort((a,b) => b.id-a.id);
            });
            setMore(data.has_more);
            await read(data.notices.filter(row=>!row.read_at).map(row=>row.id));
        } catch {if (!controller.signal.aborted) setFailure('通知を読み込めませんでした。');}
        finally {if (!controller.signal.aborted) setLoading(false);}
    },[read]);
    useEffect(()=>{void load(); return ()=>request.current?.abort();},[load]);
    useEffect(() => {
        if (!newest || newest.id === lastLiveId.current) return;
        lastLiveId.current = newest.id;
        setRows(existing => [newest, ...existing.filter(row => row.id !== newest.id)]);
        void read([newest.id]).catch(() => setFailure('新着通知を既読にできませんでした。'));
    }, [newest, read]);
    async function markAll() {
        setMarkingAll(true);
        setBulkError('');
        const latestDisplayed = rows[0]?.id ?? 0;
        try {
            const readAt = await readAll();
            setRows(existing => existing.map(row => row.read_at || row.id > latestDisplayed ? row : {...row, read_at:readAt}));
        } catch {
            setBulkError('全てを既読にできませんでした。もう一度お試しください。');
        } finally {
            setMarkingAll(false);
        }
    }
    return <SocialDialog title="お知らせ" close={close} headerAction={
        <button type="button" disabled={loading || markingAll || (!unread && !rows.some(row => !row.read_at))}
            onClick={()=>void markAll()} className="mr-7 shrink-0 rounded border border-amber-800/30 bg-amber-50 px-2 py-1 text-xs text-amber-950 hover:bg-amber-100 disabled:opacity-50">
            {markingAll ? '既読にしています…' : '全て既読にする'}
        </button>}>
        {bulkError && <p role="alert">{bulkError}</p>}
        {rows.map(row=><button type="button" key={row.id} className="block w-full rounded border-b border-amber-200 px-2 py-3 text-left hover:bg-amber-50"
            onClick={()=>open(row)}><span className={row.read_at?'text-stone-600':'font-semibold'}>{row.message}</span>{' '}
            <time className="inline-block whitespace-nowrap text-xs text-stone-500/80" dateTime={row.notified_at}>{new Date(row.notified_at).toLocaleString('ja-JP')}</time></button>)}
        {more && <button disabled={loading || markingAll} className="my-2 underline" onClick={()=>void load(rows.at(-1)?.id)}>もっと見る</button>}
        {!rows.length && !loading && !failure && <p>お知らせはまだありません。</p>}
        {loading && <p role="status">読み込み中…</p>}
        {(error || failure) && <p role="alert">{error || failure} <button className="underline" onClick={()=>void load()}>再読み込み</button></p>}
    </SocialDialog>;
}
