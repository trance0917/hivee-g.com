import axios from 'axios';
import {createContext, useContext, useEffect, useMemo, useRef, useState, type ReactNode} from 'react';
import {chatError} from './chatError';
import type {ChatMessage} from './chatMessages';
import {nextReaction, reactionBatch, reactions, reactionTarget, type Reaction, type ReactionNotice, type Summary, type Totals} from './chatReactionState';
import './ChatReactions.css';

const endpoint = '/api/chat/reactions';
const eventName = '.chat-reaction-changed';
const choices = Object.keys(reactions) as Reaction[];
type Row = {receive:(value:Summary|null)=>void; version:number};

// 表示中の発言だけをまとめて照会。連続する配信は1回にまとめ、取得中の追加分は次の組に回す。
function makeFeed() {
    const rows = new Map<number, Row>();
    const waiting = new Set<number>();
    let timer:number | undefined;
    let active:AbortController | undefined;
    let lastRead = 0;
    function schedule() {
        // 連続スクロールや同時リアクションでも照会の連投枠を使い切らない。
        if (!active && !timer && waiting.size && !document.hidden) {
            timer = window.setTimeout(fetchTotals, Math.max(180, lastRead + 650 - Date.now()));
        }
    }
    function refresh(id:number) {
        if (!rows.has(id)) return;
        waiting.add(id);
        schedule();
    }
    async function fetchTotals() {
        timer = undefined;
        const ids = [...waiting].slice(0,100);
        if (!ids.length) return;
        lastRead = Date.now();
        const versions = ids.map(id=>{
            waiting.delete(id);
            const row = rows.get(id)!;
            return {id, row, version:row.version};
        });
        const controller = active = new AbortController();
        let data:Totals | undefined;
        try {
            data = (await axios.post<Totals>(endpoint+'/query', reactionBatch(ids), {
                loadingScope:false, signal:controller.signal,
            })).data;
        } catch {
            // チャットの本文はそのまま残し、失敗した行だけ個別に再試行できる。
        }
        if (controller.signal.aborted) return;
        for (const {id, row, version} of versions) {
            if (rows.get(id) !== row || row.version !== version) continue;
            const {source, message_id} = reactionTarget(id);
            row.receive(data ? data[source][message_id] ?? {counts:{},mine:null} : null);
        }
        active = undefined;
        schedule();
    }
    return {
        refresh,
        register(id:number, receive:Row['receive']) {
            rows.set(id,{receive, version:0});
            refresh(id);
            return ()=>{ rows.delete(id); waiting.delete(id); };
        },
        // 保存より古い照会結果で、本人が付け替えた印を巻き戻さない。
        saved(id:number, next:Summary) {
            const row = rows.get(id);
            if (row) { row.version++; row.receive(next); }
        },
        listen(owner:number) {
            const personal = window.Echo.private('chat.user.'+owner);
            const global = window.Echo.channel('chat.global');
            const changed = ({source,message_id}:ReactionNotice)=>refresh(source === 'boss' ? -message_id : message_id);
            const resume = ()=>{ if (!document.hidden) rows.forEach((_,id)=>refresh(id)); };
            personal.listen(eventName,changed);
            global.listen(eventName,changed);
            document.addEventListener('visibilitychange',resume);
            window.addEventListener('online',resume);
            return ()=>{
                // 共用チャンネルを離脱せず、この表示が登録したコールバックだけを外す。
                personal.stopListening(eventName,changed);
                global.stopListening(eventName,changed);
                document.removeEventListener('visibilitychange',resume);
                window.removeEventListener('online',resume);
                active?.abort();
                active = undefined;
                window.clearTimeout(timer);
                timer = undefined;
                waiting.clear();
            };
        },
    };
}

const Feed = createContext<ReturnType<typeof makeFeed>|null>(null);

export function ChatReactions({owner, mutedKey, children}:{owner?:number; mutedKey:string; children:ReactNode}) {
    // アカウントとミュート条件が変わったら、以前の件数を使い回さない。
    const feed = useMemo(()=>owner ? makeFeed() : null,[owner,mutedKey]);
    useEffect(()=>owner && feed ? feed.listen(owner) : undefined,[owner,feed]);
    return <Feed.Provider value={feed}>{children}</Feed.Provider>;
}

export function ReactionBar({message}:{message:ChatMessage}) {
    const feed = useContext(Feed);
    if (!feed || !message.user_id) return null;
    return <ReactionButtons key={message.id} id={message.id} feed={feed}/>;
}

function ReactionButtons({id,feed}:{id:number; feed:ReturnType<typeof makeFeed>}) {
    const [summary, update] = useState<Summary|null>();
    const [error, fail] = useState('');
    const [busy, setBusy] = useState(false);
    const [open, setOpen] = useState(false);
    const container = useRef<HTMLSpanElement>(null);
    const trigger = useRef<HTMLButtonElement>(null);
    const pending = useRef<AbortController|null>(null);
    const unregister = useRef<(()=>void)|undefined>(undefined);
    useEffect(()=>{
        update(undefined);
        setBusy(false);
        setOpen(false);
        fail('');
        const node = container.current;
        let active = true;
        // 討伐の過去ログを何ページ開いても、画面外の発言を新着ごとに取り直さない。
        let observer:IntersectionObserver | undefined;
        if (node && typeof IntersectionObserver !== 'undefined') {
            observer = new IntersectionObserver(entries=>{
                if (!active) return;
                if (entries.at(-1)?.isIntersecting) unregister.current ??= feed.register(id,update);
                else { unregister.current?.(); unregister.current = undefined; }
            });
            observer.observe(node);
        } else unregister.current = feed.register(id,update);
        return ()=>{
            active = false;
            observer?.disconnect();
            unregister.current?.();
            unregister.current = undefined;
            pending.current?.abort();
            pending.current = null;
        };
    },[feed,id]);
    useEffect(()=>{
        // 最終行の選択肢が折り返された場合も、スクロール領域の外に隠さない。
        if (open && summary) container.current?.scrollIntoView({block:'nearest', inline:'nearest'});
    },[open, !!summary]);
    useEffect(()=>{
        if (!open) return;
        const hide = (e:PointerEvent)=>{ if (!container.current?.contains(e.target as Node)) setOpen(false); };
        document.addEventListener('pointerdown',hide);
        return ()=>document.removeEventListener('pointerdown',hide);
    },[open]);

    async function pick(kind:Reaction) {
        if (!summary || pending.current) return;
        const controller = pending.current = new AbortController();
        fail('');
        setBusy(true);
        try {
            const {data} = await axios.put<Summary>(endpoint,{
                ...reactionTarget(id), reaction:nextReaction(summary.mine,kind),
            },{loadingScope:false, signal:controller.signal});
            if (controller.signal.aborted) return;
            feed.saved(id,data);
            setOpen(false);
        } catch (e) {
            if (!controller.signal.aborted) fail(chatError(e));
        } finally {
            if (!controller.signal.aborted) {
                pending.current = null;
                setBusy(false);
            }
        }
    }
    return <span ref={container} className="chat-reactions" role="group" aria-label="リアクション"
        onKeyDown={e=>{
            if (open && e.key === 'Escape') {
                e.stopPropagation();
                setOpen(false);
                trigger.current?.focus();
            }
        }}>
        <button type="button" className="chat-reaction-more" ref={trigger} aria-expanded={open}
            aria-label={summary === null ? 'リアクションを再読み込み' : 'リアクションを選ぶ'}
            title={summary === null ? 'リアクションを再読み込み' : 'リアクションを選ぶ'}
            disabled={busy} onClick={()=>{
                fail('');
                // 描画直後で可視判定の通知よりタップが早い場合も、その行の件数を読み込む。
                unregister.current ??= feed.register(id,update);
                if (summary === null) { feed.refresh(id); update(undefined); setOpen(true); return; }
                setOpen(!open);
            }}>
            <svg width="17" height="17" aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round">
                <path d="M11 2a8 8 0 1 0 7 7M6 12q4 5 8 0M7 8v1m6-1v1m3-8v5m-2.5-2.5h5"/>
            </svg>
        </button>
        {/* 反応済みの絵文字は直接タップして追加・取り消しできる。展開は同じ行で行い画面端で切れないようにする。 */}
        {summary && choices.map(kind=>{
            const count = summary.counts[kind] ?? 0;
            if (!open && !count) return null;
            const [symbol,label] = reactions[kind];
            const mine = summary.mine === kind;
            return <button type="button" className="chat-reaction" key={kind} disabled={busy} aria-pressed={mine}
                title={label+(mine ? 'を取り消す' : '')} aria-label={label+' '+count+'件'+(mine ? '、取り消す' : '')}
                onClick={()=>void pick(kind)}>{symbol}{count > 0 && <small>{count}</small>}</button>;
        })}
        {open && !summary && <small role="status">{summary === null ? '取得できませんでした。もう一度お試しください。' : '読み込み中…'}</small>}
        {error && <small role="alert" className="text-red-700">{error}</small>}
    </span>;
}
