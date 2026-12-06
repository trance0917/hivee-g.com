import axios from 'axios';
import {useCallback,useEffect,useRef,useState} from 'react';
import SocialDialog from './SocialDialog';
import type {Notice} from './worldSocial';

export default function NotificationInbox({newest,read,open,close,error}: {
    newest:Notice|null;read:(ids:number[])=>Promise<void>;open:(notice:Notice)=>void;close:()=>void;error:string;
}) {
    const [rows,setRows] = useState<Notice[]>([]);
    const [more,setMore] = useState(false);
    const [loading,setLoading] = useState(false);
    const [failure,setFailure] = useState('');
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
    return <SocialDialog title="お知らせ" close={close}>
        {rows.map(row=><button type="button" key={row.id} className="block w-full rounded border-b border-amber-200 px-2 py-3 text-left hover:bg-amber-50"
            onClick={()=>open(row)}><span className={row.read_at?'text-stone-600':'font-semibold'}>{row.message}</span>
            <time className="block text-xs text-stone-600" dateTime={row.notified_at}>{new Date(row.notified_at).toLocaleString('ja-JP')}</time></button>)}
        {more && <button disabled={loading} className="my-2 underline" onClick={()=>void load(rows.at(-1)?.id)}>もっと見る</button>}
        {!rows.length && !loading && !failure && <p>お知らせはまだありません。</p>}
        {loading && <p role="status">読み込み中…</p>}
        {(error || failure) && <p role="alert">{error || failure} <button className="underline" onClick={()=>void load()}>再読み込み</button></p>}
    </SocialDialog>;
}
