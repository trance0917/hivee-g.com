import {useCallback, useEffect, useRef, useState, type RefObject} from 'react';
import axios from 'axios';
import {path, message} from './state';
import {bossMessage, type BossLine} from '../panels/chatRoomState';
import type {ChatMessage} from '../panels/chatMessages';

type History = {lines:BossLine[]; until:number|null; next:number|null};

// メインの受信欄と別に、開いている討伐だけ60件単位でさかのぼる。閉室時は本文も外す。
export function useBossChat(id:number|undefined, log:RefObject<HTMLDivElement|null>, retry:number,
    onLines:(lines:ChatMessage[])=>void, refresh:()=>void) {
    const [state, set] = useState<{id:number; lines:ChatMessage[]; older:boolean}>();
    const [error, fail] = useState('');
    const [loadingOlder, setLoadingOlder] = useState(false);
    const session = useRef<{id:number; signal:AbortSignal} | null>(null);
    const current = id && state?.id === id ? state : undefined;
    // 送信と差分取得が重なっても、同じ開催の同じ発言を一度だけ追加する。
    const addLive = useCallback((line:ChatMessage)=>{
        set(old=>!old || old.id !== line.event_id || old.lines.some(m=>m.id===line.id)
            ? old : {...old, lines:[...old.lines,line]});
    },[]);

    useEffect(()=>{
        set(undefined);
        fail('');
        setLoadingOlder(false);
        if (!id) return;
        const controller = new AbortController();
        const cursor = {id, signal:controller.signal};
        session.current = cursor;
        // 開室・復帰時にだけ履歴を取得する。通常の新着は個人チャンネルから受け取る。
        const load = async ()=>{
            try {
                const {data} = await axios.get<History>(path+'/'+id+'/chat',{
                    signal:cursor.signal, loadingScope:false,
                });
                if (cursor.signal.aborted) return;
                const lines = data.lines.map(line=>bossMessage(line,id));
                if (lines.length) onLines(lines);
                set({id,lines,older:lines.length===60});
                fail('');
            } catch (e) {
                if (cursor.signal.aborted) return;
                const status = axios.isAxiosError(e) ? e.response?.status : null;
                if (status === 403 || status === 410 || status === 409) {
                    set(undefined);
                    refresh();
                }
                fail(status === 409 ? '戦闘結果を集計中です。' : message(e));
            }
        };
        void load();
        return ()=>{controller.abort(); session.current=null;};
    }, [id, retry, onLines, refresh]);

    async function older() {
        const cursor = session.current;
        const before = current?.lines[0];
        if (!cursor || !before || loadingOlder) return;
        setLoadingOlder(true);
        try {
            const {data} = await axios.get<History>(path+'/'+cursor.id+'/chat', {
                params:{before:-before.id}, signal:cursor.signal, loadingScope:false,
            });
            if (cursor.signal.aborted) return;
            // 前のページを挿入しても、読んでいた先頭行が動かないようにする。
            const el = log.current;
            const fromBottom = el && el.scrollHeight - el.scrollTop;
            const lines = data.lines.map(line=>bossMessage(line,cursor.id));
            set(old=>old && {...old, lines:[...lines,...old.lines], older:data.lines.length===60});
            if (el && fromBottom != null) requestAnimationFrame(()=>{
                if (!cursor.signal.aborted) el.scrollTop = el.scrollHeight - fromBottom;
            });
            fail('');
        } catch (e) {
            if (!cursor.signal.aborted) fail(message(e));
        } finally {
            if (!cursor.signal.aborted) setLoadingOlder(false);
        }
    }

    async function post(eventId:number, body:string, signal:AbortSignal, loadingScope: string) {
        // 送信と再取得が重なっても直前の発言から順番に取り込む。
        const cursor = session.current;
        if (!cursor || cursor.id !== eventId) throw new Error('討伐の参加先が変わりました。');
        const last = current?.lines.at(-1);
        const {data} = await axios.post<History>(path+'/'+eventId+'/chat',{body,after:last ? -last.id : 0},{signal,loadingScope});
        if (!signal.aborted && !cursor.signal.aborted) {
            const lines = data.lines.map(line=>bossMessage(line,eventId));
            onLines(lines);
            lines.forEach(addLive);
        }
    }

    return {lines:current?.lines, error, older:current?.older ? older : undefined, loadingOlder, post, addLive};
}
