import {DESTINATION_GUIDE} from '../../hooks/useFairyDestinations';
import {useWorldMapController} from '../../context/WorldMapContext';
import {bossCenter} from '../bosses/bossProgress';
import { useCallback, useContext, useEffect, useId, useLayoutEffect, useRef, useReducer, useState, type FormEvent } from 'react';
import { PanelLoadingScope } from '@/stores/useApiLoading';
import axios from 'axios';
import {LIVE_NOTICE, PROFILE_MESSAGE, useWorldSocial, type Notice} from '../social/worldSocial';
import {useUserModeration} from '../social/userModeration';
import {directNotice, OPEN_DIRECT_CHAT} from '../social/browserNotices';
import {deliverAccountNotice} from '../settings/notificationPreferences';
import {useReadDirectMessages} from './useReadDirectMessages';
import ChatRecipientLookup from './ChatRecipientLookup';
import {useChatLocation} from './useChatLocation';
import { chatError } from './chatError';
import { CHAT_MESSAGE_LIMIT, chatComposerReducer, chatMessageLength, draftKey, initialComposer, makeChatPayload, type ChatDestination, type ChatRecipient } from './chatComposer';
import { useUser } from '@/stores/useInitialDataStore';
import { ChatHelp, ChatLauncher, ChatWindow, ChatPortrait, type ChatHudProps } from './ChatHud';
import { CHAT_TYPES, HISTORY_LIMIT, addBossAppearance, chatByline, latestBossAppearance, latestChatMessage, matchesChatVillage, receivedTimeline, replaceChatHistory, tabTimeline, trimTimeline, type BossAppearance, type ChatKind, type ChatMessage, type TimelineItem } from './chatMessages';
import './ChatPanel.css';

type ChatHistoryResponse = {
    messages: ChatMessage[];
    unread_direct_ids: number[];
};

const KINDS = Object.keys(CHAT_TYPES) as ChatKind[];

export default function ChatPanel(props: ChatHudProps) {
    const user = useUser();
    const scope = useId();
    // アカウントまたは所属村が替わったら、前の下書きや受信履歴を引き継がない。
    return <PanelLoadingScope.Provider value={scope}>
        <ChatSession key={`${user?.id}:${user?.village_id}`} {...props} user={user} />
    </PanelLoadingScope.Provider>;
}

function ChatSession({ mode, onModeChange, user }: ChatHudProps & {user: ReturnType<typeof useUser>}) {
    const map = useWorldMapController();
    const isVisible = mode === 'open';
    // 送信中はフレーム、履歴の取得中は本文だけに表示し、続けて別タブを選べるようにする。
    const loadingScope = useContext(PanelLoadingScope);
    const [filter, setFilter] = useState<ChatKind | null>(null);
    const [timeline, setTimeline] = useState<TimelineItem[]>([]);
    const [helpOpen, setHelpOpen] = useState(false);
    const muted = useUserModeration(s => s.muted);
    // フォーカス復帰時の同期で集合だけが作り直されても、読んでいる位置を維持する。
    const mutedKey = [...muted].sort().join(',');
    const ready = useUserModeration(s => !user || (s.ownerId === user.id && s.ready));
    const muteError = useUserModeration(s => s.error);
    // 通常表示・縮小時の最新1件・未読バッジに同じ除外条件を適用する。
    const received = receivedTimeline(timeline, muted, ready);
    const [composer, dispatch] = useReducer(chatComposerReducer, initialComposer);
    const { destination, recipient } = composer;
    // 「すべて」を読むだけでは位置情報を求めない。読み書きのどちらかで通常を選んだときだけ有効。
    const normalSelected = filter === 'normal' || destination === 'normal';
    const location = useChatLocation(user?.id, isVisible && normalSelected);
    const key = draftKey(composer);
    const input = composer.drafts[key] ?? '';
    const inputLength = chatMessageLength(input);
    const overLimit = inputLength > CHAT_MESSAGE_LIMIT;
    const canWrite = !!user && (destination !== 'village' || user.village_id != null)
        && (destination !== 'direct' || !!recipient);
    const [isSending, setIsSending] = useState(false);
    const [isLocating, setIsLocating] = useState(false);
    const submission = useRef<AbortController | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);
    const [historyError, setHistoryError] = useState<string | null>(null);
    const [retry, retryHistory] = useReducer(n => n + 1, 0);
    const [unreadIds, setUnreadIds] = useState<number[]>([]);
    const [newDirect, setNewDirect] = useState<number | null>(null);
    const pending = useRef<{ids: Set<number>; direct: Set<number>} | null>(null);
    const logRef = useRef<HTMLDivElement>(null);
    // 履歴をさかのぼっている間は新着で読んでいる行を押し流さない。
    const followLatest = useRef(true);
    // 新着だけで過去の発言を読んでいる位置が変わらないよう、復帰操作の関数を固定する。
    const restoreLatest = useCallback(() => {
        followLatest.current = true;
        const log = logRef.current;
        if (log) log.scrollTop = log.scrollHeight;
    }, []);
    // 縮小中も個人の本文を表示するが、開いた窓で自分宛の行が見えてから既読にする。
    const readIds = useReadDirectMessages(logRef, !!user && ready && !loading && isVisible && (!filter || filter === 'direct'));
    const inputRef = useRef<HTMLInputElement>(null);
    const nextSystemId = useRef(0);

    // 同じ発言が送信結果・配信・履歴に含まれても、本文と未読はIDごとに1件だけ残す。
    const receiveMessage = useCallback((message: ChatMessage) => {
        pending.current?.ids.add(message.id);
        setTimeline(previous => {
            if (previous.some(row => row.kind === 'message' && row.message.id === message.id)) return previous;
            const row: TimelineItem = {kind:'message', message};
            return trimTimeline([...previous, row]);
        });
        if (user?.id && message.type === 4 && message.recipient_user_id === user.id) {
            pending.current?.direct.add(message.id);
            setUnreadIds(ids => [...new Set([...ids, message.id])].slice(-HISTORY_LIMIT));
            setNewDirect(message.user_id);
        }
    }, [user?.id]);

    const {openNotice, openProfile} = useWorldSocial();
    useEffect(() => {
        const guide = (event: Event) => {
            const row: TimelineItem = {kind: 'guide', id: ++nextSystemId.current, text: (event as CustomEvent<string>).detail};
            setTimeline(previous => trimTimeline([...previous, row]));
        };
        window.addEventListener(DESTINATION_GUIDE, guide);
        const noticeReceived = (event: Event) => {
            const payload = (event as CustomEvent<{userId:number; notice:Notice}>).detail;
            if (payload.userId !== user?.id) return;
            const entry: TimelineItem = {kind: 'notice', notice: payload.notice};
            setTimeline(previous => previous.some(row => row.kind === 'notice' && row.notice.id === payload.notice.id)
                ? previous : trimTimeline([...previous, entry]));
        };
        const messageSent = (event: Event) => {
            const message = (event as CustomEvent<ChatMessage>).detail;
            if (message.user_id === user?.id) receiveMessage(message);
        };
        const showDirect = () => setFilter('direct');
        window.addEventListener(OPEN_DIRECT_CHAT, showDirect);
        window.addEventListener(LIVE_NOTICE, noticeReceived);
        window.addEventListener(PROFILE_MESSAGE, messageSent);
        return () => {
            window.removeEventListener(DESTINATION_GUIDE, guide);
            window.removeEventListener(OPEN_DIRECT_CHAT, showDirect);
            window.removeEventListener(LIVE_NOTICE, noticeReceived);
            window.removeEventListener(PROFILE_MESSAGE, messageSent);
        };
    }, [user?.id, receiveMessage]);

    // 「すべて」で本文を読んだ場合も、個人タブを開くまで新着の目印を残す。メール用の既読処理は従来どおり。
    const unread = ready ? unreadIds.filter(id => !readIds.has(id)).length : 0;
    const showDirectDot = unread > 0 || (ready && newDirect !== null && !muted.has(newDirect));
    useEffect(() => {
        if (filter === 'direct' && isVisible && !loading && !historyError) setNewDirect(null);
    }, [filter, isVisible, loading, historyError, newDirect]);
    // システム案内は全フィルターで表示し、チャット投稿と同じ場所でスクロールさせる。
    const visibleTimeline = tabTimeline(received, filter);

    useLayoutEffect(() => {
        // 閉じている間は地図をスクロールさせず、再表示時に最新の発言を見せる。
        // 受信行を既読判定する前に表示位置を決め、開いた瞬間に古いDMが既読になるのを防ぐ。
        const log = logRef.current;
        if (!isVisible || !log) return;
        restoreLatest();
        // 履歴の展開、宛先欄や文字数表示の出入りでも最終行を入力欄の上に保つ。
        const resize = new ResizeObserver(() => {
            if (followLatest.current) log.scrollTop = log.scrollHeight;
        });
        resize.observe(log);
        return () => resize.disconnect();
    }, [filter, isVisible, ready, restoreLatest]);

    useLayoutEffect(() => {
        const log = logRef.current;
        if (log && followLatest.current) log.scrollTop = log.scrollHeight;
    }, [timeline, loading]);

    useEffect(() => {
        let active = true;
        const controller = new AbortController();
        let userChannel: string | null = null;
        const echo = window.Echo;

        const receive = (message: ChatMessage) => {
            // 更新前のキューに残る旧形式の発言は通常として表示しない。
            if (!active || ![1, 2, 3, 4].includes(message.type)) return;
            // 配信中に所属が変わることもあるため、履歴とリアルタイムで同じ村だけを扱う。
            if (!matchesChatVillage(message, user?.village_id)) return;
            // 公開チャンネルの投稿でも、ミュート中は既存の履歴やスクロール位置を押し出さない。
            const current = useUserModeration.getState();
            if (user && current.ownerId === user.id && current.muted.has(message.user_id)) return;
            // 自分の投稿のエコーと初期履歴も同じ一覧にまとめ、縮小中の1件はこの一覧から選ぶ。
            receiveMessage(message);
        };

        // 公開チャンネルは未ログインでも購読できる。
        echo.channel('chat.global').listen('.chat-message', receive);
        // DM・所属村・通常を同じ個人チャンネルで受信。配信先の判定はサーバーで行う。
        if (user) {
            userChannel = `chat.user.${user.id}`;
            const personal = echo.private(userChannel);
            // 地域を照合したサーバーからの案内だけを受け取る。DMの通知や既読処理は通さない。
            personal.listen('.boss-appeared', (boss: BossAppearance) => {
                if (active) setTimeline(previous => addBossAppearance(previous, boss));
            });
            personal.listen('.chat-message', (message: ChatMessage) => {
                receive(message);
                const notice = directNotice(user.id, message);
                if (!active || !notice) return;
                // ブラウザ通知の準備中にミュートされた場合も送出前に確認する。
                const allowed = () => {
                    const state = useUserModeration.getState();
                    return state.ownerId === user.id && state.ready && !state.muted.has(message.user_id);
                };
                if (allowed()) void deliverAccountNotice(user.id, notice, controller.signal, allowed);
            });
        }

        return () => {
            active = false;
            controller.abort();
            submission.current?.abort();
            echo.leave('chat.global');
            if (userChannel) echo.leave(userChannel);
        };
    }, [user?.id, user?.village_id, receiveMessage]);

    // タブを連打しても、古い応答が後から画面を上書きしない。購読や送信処理は切断しない。
    useLayoutEffect(() => {
        if (!ready) return;
        const controller = new AbortController();
        const incoming = {ids: new Set<number>(), direct: new Set<number>()};
        pending.current = incoming;
        setLoading(true);
        setHistoryError(null);
        axios.get<ChatHistoryResponse>('/api/chat/messages', {
            params: {filter: filter ?? 'all'}, loadingScope: false, signal: controller.signal,
        }).then(({data}) => {
            if (controller.signal.aborted) return;
            const history = data.messages.filter(m => matchesChatVillage(m, user?.village_id));
            setTimeline(previous => replaceChatHistory(previous, filter, history, incoming.ids));
            setUnreadIds([...new Set([...data.unread_direct_ids, ...incoming.direct])].slice(-HISTORY_LIMIT));
        }).catch(err => {
            if (!controller.signal.aborted) setHistoryError(chatError(err));
        }).finally(() => {
            // 履歴の取得結果にかかわらず、初回案内はヘッダーの「？」だけにする。
            if (controller.signal.aborted) return;
            pending.current = null;
            setLoading(false);
        });
        return () => {
            controller.abort();
            pending.current = null;
        };
    }, [filter, ready, mutedKey, retry, user?.village_id]);

    const selectRecipient = (person: ChatRecipient) => {
        dispatch({ type: 'address', recipient: person });
        setError(null);
        window.requestAnimationFrame(() => inputRef.current?.focus());
    };

    const send = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const text = input.trim();
        if (text === '/help') {
            // ローカルのヘルプ。チャットAPIへは送信せず、DBにも保存しない。
            setHelpOpen(true);
            dispatch({ type: 'clear', key });
            return;
        }

        const payload = makeChatPayload(composer);
        if (!canWrite || !payload || overLimit || submission.current) return;

        const controller = new AbortController();
        submission.current = controller;
        setIsSending(true);
        setError(null);

        try {
            let locationId: string | undefined;
            if (payload.type === 'normal') {
                // 移動中の発言を古い場所に送らない。測位の失敗時は下書きと宛先を維持する。
                setIsLocating(true);
                locationId = await location.refresh();
                if (!locationId) return;
            }

            // 測位中に画面を離れたときは、古い下書きを送らない。
            if (controller.signal.aborted) return;
            setIsLocating(false);
            const { data } = await axios.post<{ message: ChatMessage }>('/api/chat/send', {
                ...payload,
                ...(locationId && {location_id: locationId}),
            }, { loadingScope, signal: controller.signal });
            if (controller.signal.aborted) return;
            // 自分で送信したときは新しい発言に戻る。配信が先着した場合も同じ。
            followLatest.current = true;
            if (matchesChatVillage(data.message, user?.village_id)) {
                receiveMessage(data.message);
            }
            dispatch({ type: 'clear', key });
        } catch (err) {
            // 測位・通信・バリデーションのエラーからそのまま再送できる。
            if (!controller.signal.aborted) setError(chatError(err));
        } finally {
            submission.current = null;
            if (!controller.signal.aborted) {
                setIsLocating(false);
                setIsSending(false);
            }
        }
    };

    // 表示フィルターの変更で送り先や編集中の下書きは変えない。
    if (!isVisible) {
        // 表示中のタブを問わず最新の1件を残す。アイコンだけのときは本文を描画しない。
        const latest = mode === 'mini' ? latestChatMessage(received) : undefined;
        const boss = mode === 'mini' ? latestBossAppearance(received) : undefined;
        // 送信日時は履歴に残し、縮小欄と会話の見出しでは種類と相手の名前を優先する。
        const preview = boss ? {
            kind: 'boss' as const, label: 'ボス出現', isSentDirect: false,
            partner: boss.name + 'が出現', body: boss.place,
        } : latest && {
            ...chatByline(latest, user?.id),
            body: latest.message,
        };
        return <ChatLauncher mode={mode} unread={unread} preview={preview} onModeChange={onModeChange}
            onPreview={() => { if (preview && preview.kind !== 'boss') setFilter(preview.kind); onModeChange('open'); }} />;
    }

    return <>
        <ChatWindow onModeChange={onModeChange} onRestore={restoreLatest} onHelp={() => setHelpOpen(true)} filters={
            <div className="chat-filters" role="group" aria-label="チャットの表示フィルター">
                {/* 単一選択。種類を直接選べるよう、狭い画面でも4種類を同じ順に並べる。 */}
                <button type="button" aria-pressed={!filter} onClick={() => setFilter(null)}>すべて</button>
                {KINDS.map(kind => <button key={kind} type="button" data-kind={kind} aria-pressed={filter === kind}
                    title={kind === 'normal' ? '位置情報を使って半径5マスの会話に参加' : undefined}
                    onClick={() => setFilter(kind)}>{CHAT_TYPES[kind]}
                    {kind === 'direct' && showDirectDot && <span className="chat-direct-dot">
                        <span className="sr-only">{unread ? `未読${unread}件` : '新着あり'}</span>
                    </span>}
                </button>)}
            </div>
        }>
            <div ref={logRef} className="chat-timeline" role="log" aria-live="polite"
                onScroll={({currentTarget: log}) => {
                    followLatest.current = log.scrollHeight - log.clientHeight - log.scrollTop <= 4;
                }}>
                {((ready && loading) || (!ready && !muteError)) && <p className="text-slate-400">履歴を読み込み中...</p>}
                {historyError && <p role="alert">{historyError} <button type="button" className="underline" onClick={retryHistory}>再試行</button></p>}
                {!ready && muteError && <p role="alert">{muteError}
                    <button type="button" className="underline" onClick={()=>void useUserModeration.getState().refresh()}>再試行</button>
                </p>}
                {!loading && visibleTimeline.map((item) => {
                    if (item.kind === 'guide') return <p key={'guide-'+item.id} className="text-amber-900">{item.text}</p>;
                    if (item.kind === 'boss') {
                        const {boss} = item;
                        // 地図を見渡せるように縮小し、一覧から選んだときと同じマスの中心へ移動する。
                        return <p key={'boss-'+boss.id} className="text-amber-900">
                            <button type="button" disabled={!map.ready} className="py-1 text-left disabled:opacity-60"
                                onClick={() => { onModeChange('mini'); map.focusVillage(bossCenter(boss)); }}>
                                <strong>［ボス出現］</strong>{boss.place}に{boss.name}が現れました。<span className="underline">地図へ</span>
                            </button>
                        </p>;
                    }
                    if (item.kind === 'notice') {
                        return <p key={'notice-'+item.notice.id} className="text-amber-900">
                            <button type="button" className="text-left hover:underline" onClick={() => openNotice(item.notice)}>［通知］{item.notice.message}</button>
                        </p>;
                    }

                    const message = item.message;
                    const { kind, partner, label, isSentDirect } = chatByline(message, user?.id);
                    // DMは画面に表示されている「相手」、それ以外は発言者を返信先にする。
                    // 同名のユーザーにも正しく届くよう、公開IDとユーザーIDを組み合わせて確認する。
                    const replyTextId = isSentDirect ? message.recipient_user_text_id : message.sender_user_text_id;
                    const replyUserId = isSentDirect ? message.recipient_user_id : message.user_id;
                    // 公開ID不明の旧履歴と、自分自身への返信は操作不可（サーバーも自己DMを拒否）。
                    const canReply = !!user && !isSending && !!replyTextId && replyUserId !== null && replyUserId !== user.id;
                    return (
                        <div key={message.id} data-incoming-dm={kind === 'direct' && message.recipient_user_id === user?.id && unreadIds.includes(message.id) ? message.id : undefined}
                            className="chat-line" data-kind={kind} data-sent={isSentDirect} title={label}>
                            <ChatPortrait name={partner} url={isSentDirect ? message.recipient_avatar_url : message.sender_avatar_url}/>
                            <div className="min-w-0">
                                <div className="chat-byline">
                                    {/* 発言の種類・個人の送受信は色分けし、読み上げにも残す。 */}
                                    <span className="sr-only">{label} </span>
                                    {user?.village_id && replyUserId != null ? (
                                        <button type="button" onClick={() => openProfile(replyUserId,
                                            // 自分が送った個人宛の控えを相手の発言として扱わない。
                                            !isSentDirect && message.user_id !== user.id
                                                ? {source:'chat',message_id:message.id} : undefined)}
                                            title={`${partner}の村民手帳を開く`} aria-label={`${partner}の村民手帳を開く`}>{partner}</button>
                                    ) : <strong>{partner}</strong>}
                                </div>
                                <p>{message.message}</p>
                            </div>
                            {canReply && <button type="button" title={`${partner}に個人チャットで返信`}
                                aria-label={`${partner}に個人チャットで返信`}
                                onClick={() => selectRecipient({id:replyUserId, name:partner, text_id:replyTextId})}
                                className="chat-reply">
                                <svg aria-hidden="true" viewBox="0 0 24 24" className="size-4" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
                                    <path d="m10 5-7 6 7 6M3 11h10a7 7 0 0 1 7 7"/>
                                </svg>
                            </button>}
                        </div>
                    );
                })}
            </div>

            {error && <p role="alert" className="px-[8px] py-[2px] text-[12px] text-red-600">{error}</p>}
            {normalSelected && <div className="chat-location" role="status">
                <span>{!user ? '通常チャットにはログインが必要です。' : location.error ||
                    (location.ready ? '通常 · GPS利用中（半径5マス）' : '通常 · 現在地を確認中…')}</span>
                {location.error && <button type="button" onClick={location.retry}>再試行</button>}
                {user && <button type="button" disabled={isSending} onClick={() => {
                    if (filter === 'normal') setFilter(null);
                    if (destination === 'normal') dispatch({type:'select', destination:'village'});
                    setError(null);
                }}>GPSを停止</button>}
            </div>}
            {destination === 'direct' && (recipient ? (
                <div className="flex items-center gap-2 px-2 pt-1 text-[13px] text-orange-800">
                    <span className="truncate">{recipient.name}（@{recipient.text_id}）</span>
                    <button type="button" className="shrink-0 size-8" aria-label="宛先を変更" disabled={isSending}
                        onClick={() => { dispatch({ type: 'address', recipient: null }); setError(null); }}>×</button>
                </div>
            ) : <ChatRecipientLookup onSelect={selectRecipient} />)}
            <form onSubmit={send} className="chat-compose">
                <select aria-label="チャットの送り先" value={destination} disabled={!user || isSending}
                    onChange={(event) => {
                        dispatch({ type: 'select', destination: event.target.value as ChatDestination });
                        setError(null);
                    }}
                    className="chat-target">
                    {KINDS.map(kind => <option key={kind} value={kind}>{CHAT_TYPES[kind]}</option>)}
                </select>
                <input
                    ref={inputRef}
                    type="text"
                    value={user ? input : ''}
                    onChange={(event) => dispatch({ type: 'edit', text: event.target.value })}
                    placeholder={!user ? 'ログインしてチャットを送信' : canWrite ? 'メッセージを入力'
                        : destination === 'direct' ? '宛先を選んでください' : '入村後に村チャットが使えます'}
                    readOnly={!canWrite || isSending}
                    aria-label="チャット入力"
                    aria-invalid={overLimit || undefined}
                    aria-describedby={user ? 'chat-message-length' : undefined}
                    className="chat-input"
                />
                {user && (
                    <span id="chat-message-length" className={`chat-length ${overLimit ? 'font-semibold text-red-700' : ''}`}>
                        {inputLength} / {CHAT_MESSAGE_LIMIT}
                    </span>
                )}
                <button
                    type="submit"
                    disabled={!canWrite || inputLength === 0 || overLimit || isSending || (destination === 'normal' && !location.ready)}
                    className="chat-send"
                >
                    {isLocating ? '測位中' : isSending ? '送信中' : destination === 'global'
                        ? '全体に送信' : '送信'}
                </button>
            </form>
        </ChatWindow>
        {helpOpen && <ChatHelp close={() => setHelpOpen(false)}/>}
    </>;
}
