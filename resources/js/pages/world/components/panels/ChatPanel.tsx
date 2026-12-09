import {DESTINATION_GUIDE} from '../../hooks/useFairyDestinations';
import { useContext, useEffect, useRef, useReducer, useState, type FormEvent } from 'react';
import { PanelLoadingScope } from '@/stores/useApiLoading';
import axios from 'axios';
import {LIVE_NOTICE, PROFILE_MESSAGE, useWorldSocial, type Notice} from '../social/worldSocial';
import {directNotice, OPEN_DIRECT_CHAT} from '../social/browserNotices';
import {deliverAccountNotice} from '../settings/notificationPreferences';
import {useReadDirectMessages} from './useReadDirectMessages';
import ChatRecipientLookup from './ChatRecipientLookup';
import { H3_RESOLUTION } from '@/pages/world/map/config';
import { getShoutOrigin } from './shoutLocation';
import { chatError } from './chatError';
import { CHAT_MESSAGE_LIMIT, chatComposerReducer, chatMessageLength, draftKey, initialComposer, isShoutDestination, makeChatPayload, type ChatDestination, type ChatRecipient } from './chatComposer';
import { useUser } from '@/stores/useInitialDataStore';

/** 全チャットをひとつのタイムラインに表示。種類切替では再取得しない。 */
type ChatKind = 'normal' | 'village' | 'global' | 'direct' | 'nearby';

type ChatMessage = {
    id: number;
    type: number;
    user_id: number;
    sender_user_name: string | null;
    sender_user_text_id: string | null;
    recipient_user_id: number | null;
    recipient_user_name: string | null;
    recipient_user_text_id: string | null;
    message: string;
    created_at: string | null;
};

type ChatHistoryResponse = {
    messages: ChatMessage[];
};

// システム案内もチャットと同じ時系列に積み、後続の投稿で上へ流す。
type TimelineItem =
    | {kind: 'guide'; id: number; text: string}
    | { kind: 'message'; message: ChatMessage }
    | { kind: 'notice'; notice: Notice }
    | { kind: 'system'; id: number; content: 'intro' | 'help' };

const CHAT_TYPES: Record<ChatKind, { label: string; dot: string; color: string }> = {
    normal:  { label: '通常', dot: 'bg-slate-300', color: 'text-slate-600' },
    village: { label: '村', dot: 'bg-pink-400', color: 'text-pink-500' },
    global:  { label: '全体', dot: 'bg-sky-400', color: 'text-sky-500' },
    direct:  { label: '個人', dot: 'bg-orange-400', color: 'text-orange-500' },
    nearby:  { label: '叫ぶ', dot: 'bg-emerald-400', color: 'text-emerald-500' },
};

const KINDS = Object.keys(CHAT_TYPES) as ChatKind[];
const MESSAGE_LIMIT = 200;
const TIMELINE_LIMIT = MESSAGE_LIMIT + 50;

function messageKind(type: number): ChatKind {
    switch (type) {
        case 2: return 'village';
        case 3: return 'global';
        case 4: return 'direct';
        case 7:
        case 8: return 'nearby';
        default: return 'normal';
    }
}

function formatSender(kind: ChatKind, sender: string): string {
    switch (kind) {
        case 'global': return `${sender}`;
        case 'village': return `${sender}`;
        case 'direct': return `(${sender})`;
        default: return sender;
    }
}

function mergeMessages(previous: ChatMessage[], incoming: ChatMessage[]): ChatMessage[] {
    const byId = new Map<number, ChatMessage>();
    for (const message of previous) byId.set(message.id, message);
    for (const message of incoming) byId.set(message.id, message);
    return [...byId.values()].sort((a, b) => a.id - b.id).slice(-MESSAGE_LIMIT);
}

function appendMessages(previous: TimelineItem[], incoming: ChatMessage[]): TimelineItem[] {
    const existingIds = new Set(
        previous.filter((item) => item.kind === 'message').map((item) => item.message.id),
    );
    const fresh = incoming
        .filter((message) => !existingIds.has(message.id))
        .sort((a, b) => a.id - b.id)
        .map((message): TimelineItem => ({ kind: 'message', message }));

    return [...previous, ...fresh].slice(-TIMELINE_LIMIT);
}

export default function ChatPanel({ isVisible }: { isVisible: boolean }) {
    const user = useUser();
    // アカウントまたは所属村が替わったら、前の下書きや受信履歴を引き継がない。
    return <ChatSession key={`${user?.id}:${user?.village_id}`} isVisible={isVisible} user={user} />;
}

function ChatSession({ isVisible, user }: { isVisible: boolean; user: ReturnType<typeof useUser> }) {
    // 履歴の取得と送信のどちらも、チャットを囲んでいるフレームに表示する。
    const loadingScope = useContext(PanelLoadingScope);
    const [visibleKinds, setVisibleKinds] = useState<ChatKind[]>(KINDS);
    const [timeline, setTimeline] = useState<TimelineItem[]>([]);
    const [composer, dispatch] = useReducer(chatComposerReducer, initialComposer);
    const { destination, recipient } = composer;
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
    const logRef = useRef<HTMLDivElement>(null);
    useReadDirectMessages(logRef, !!user && isVisible && visibleKinds.includes('direct'));
    const inputRef = useRef<HTMLInputElement>(null);
    const nextSystemId = useRef(0);

    const {openNotice, openProfile} = useWorldSocial();
    useEffect(() => {
        const guide = (event: Event) => {
            const row: TimelineItem = {kind: 'guide', id: ++nextSystemId.current, text: (event as CustomEvent<string>).detail};
            setTimeline(previous => [...previous, row].slice(-TIMELINE_LIMIT));
        };
        window.addEventListener(DESTINATION_GUIDE, guide);
        const noticeReceived = (event: Event) => {
            const payload = (event as CustomEvent<{userId:number; notice:Notice}>).detail;
            if (payload.userId !== user?.id) return;
            const entry: TimelineItem = {kind: 'notice', notice: payload.notice};
            setTimeline(previous => previous.some(row => row.kind === 'notice' && row.notice.id === payload.notice.id)
                ? previous : [...previous, entry].slice(-TIMELINE_LIMIT));
        };
        const messageSent = (event: Event) => {
            const message = (event as CustomEvent<ChatMessage>).detail;
            if (message.user_id === user?.id) setTimeline(previous => appendMessages(previous, [message]));
        };
        const showDirect = () => setVisibleKinds(['direct']);
        window.addEventListener(OPEN_DIRECT_CHAT, showDirect);
        window.addEventListener(LIVE_NOTICE, noticeReceived);
        window.addEventListener(PROFILE_MESSAGE, messageSent);
        return () => {
            window.removeEventListener(DESTINATION_GUIDE, guide);
            window.removeEventListener(OPEN_DIRECT_CHAT, showDirect);
            window.removeEventListener(LIVE_NOTICE, noticeReceived);
            window.removeEventListener(PROFILE_MESSAGE, messageSent);
        };
    }, [user?.id]);

    const allSelected = visibleKinds.length === KINDS.length;
    // システム案内は全フィルターで表示し、チャット投稿と同じ場所でスクロールさせる。
    const visibleTimeline = timeline.filter(
        (item) => item.kind !== 'message' || visibleKinds.includes(messageKind(item.message.type)),
    );

    useEffect(() => {
        // 閉じている間は地図をスクロールさせず、再表示時に最新の発言を見せる。
        const log = logRef.current;
        if (isVisible && log) log.scrollTop = log.scrollHeight;
    }, [timeline, visibleKinds, isVisible]);

    useEffect(() => {
        let active = true;
        const controller = new AbortController();
        let userChannel: string | null = null;
        const echo = window.Echo;

        const receive = (message: ChatMessage) => {
            if (active) setTimeline((previous) => appendMessages(previous, [message]));
        };

        // 公開チャンネルは未ログインでも購読できる。
        echo.channel('chat.global').listen('.chat-message', receive);
        // DM・所属村・叫びを同じ個人チャンネルで受信。配信先の住民判定はサーバーで行う。
        if (user) {
            userChannel = `chat.user.${user.id}`;
            echo.private(userChannel).listen('.chat-message', (message: ChatMessage) => {
                receive(message);
                if (active) void deliverAccountNotice(user.id, directNotice(user.id, message), controller.signal);
            });
        }

        const initialize = async () => {
            setLoading(true);
            setError(null);
            setTimeline([]);
            try {
                const { data } = await axios.get<ChatHistoryResponse>('/api/chat/messages', {
                    loadingScope,
                    signal: controller.signal,
                });
                if (!active) return;

                // 履歴は先頭に配置。取得中に届いたイベントはIDで重複排除する。
                setTimeline((previous) => {
                    const existingMessages = previous
                        .filter((item) => item.kind === 'message')
                        .map((item) => item.message);
                    const history = mergeMessages(existingMessages, data.messages)
                        .map((message): TimelineItem => ({ kind: 'message', message }));
                    const localItems = previous.filter((item) => item.kind !== 'message');
                    return [...history, ...localItems].slice(-TIMELINE_LIMIT);
                });
            } catch (err) {
                if (active) setError(chatError(err));
            } finally {
                if (active) {
                    // 履歴の取得結果にかかわらず、初回案内はタイムラインへ1件追加する。
                    const id = ++nextSystemId.current;
                    const introItem: TimelineItem = { kind: 'system', id, content: 'intro' };
                    setTimeline((previous) => [
                        ...previous,
                        introItem,
                    ].slice(-TIMELINE_LIMIT));
                    setLoading(false);
                }
            }
        };

        void initialize();

        return () => {
            active = false;
            controller.abort();
            submission.current?.abort();
            echo.leave('chat.global');
            if (userChannel) echo.leave(userChannel);
        };
    }, [user?.id, user?.village_id, loadingScope]);

    // 単一選択。選択中の種類を再度押してもOFFにはしない。
    const selectKind = (kind: ChatKind) => {
        setVisibleKinds([kind]);
    };

    const selectRecipient = (person: ChatRecipient) => {
        dispatch({ type: 'address', recipient: person });
        setError(null);
        window.requestAnimationFrame(() => inputRef.current?.focus());
    };

    const openHelp = () => {
        // ヘルプをチャットタイムラインに1件追加（API/DBには保存しない）。
        const id = ++nextSystemId.current;
        const helpItem: TimelineItem = { kind: 'system', id, content: 'help' };
        setTimeline((previous) => [
            ...previous,
            helpItem,
        ].slice(-TIMELINE_LIMIT));
        setError(null);
    };

    const send = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const text = input.trim();
        if (text === '/help') {
            // ローカルのヘルプ。チャットAPIへは送信せず、DBにも保存しない。
            openHelp();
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
            let origin: string | undefined;
            if (isShoutDestination(payload.type)) {
                // 茶禁中の人には、位置情報の許可を求める前に残り時間を案内する。
                await axios.get('/api/chat/send-permission', { loadingScope, signal: controller.signal });
                if (controller.signal.aborted) return;
                setIsLocating(true);
                try {
                    origin = await getShoutOrigin(H3_RESOLUTION);
                } catch (err) {
                    if (!controller.signal.aborted) setError(err instanceof Error ? err.message : '現在地を取得できませんでした。');
                    return;
                }
            }

            // 測位中に画面を離れたときは、古い下書きを送らない。
            if (controller.signal.aborted) return;
            setIsLocating(false);
            const { data } = await axios.post<{ message: ChatMessage }>('/api/chat/send', {
                ...payload,
                ...(origin === undefined ? {} : { origin_h3: origin }),
            }, { loadingScope, signal: controller.signal });
            if (controller.signal.aborted) return;
            setTimeline((previous) => appendMessages(previous, [data.message]));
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

    return (
        <section className="relative flex h-full min-w-0 flex-col" aria-label="チャット">
            <div className="absolute right-[5px] top-[-17px] bg-white/70 p-[4px] border rounded-[5px] border-yellow-300/70 flex flex-wrap gap-[5px]" aria-label="チャットの表示フィルター">
                <button
                    type="button"
                    onClick={() => setVisibleKinds(KINDS)}
                    aria-pressed={allSelected}
                    title="すべて表示"
                    aria-label="すべて表示"
                    className={`grid h-[18px] w-[18px] place-items-center rounded-full border border-slate-300 bg-slate-400 text-[8px] text-white ${allSelected ? 'opacity-100' : 'opacity-40'}`}
                >All</button>
                {KINDS.map((kind) => (
                    <button
                        key={kind}
                        type="button"
                        title={`${CHAT_TYPES[kind].label}チャットのみ表示`}
                        aria-label={`${CHAT_TYPES[kind].label}チャットのみ表示`}
                        aria-pressed={visibleKinds.includes(kind)}
                        onClick={() => selectKind(kind)}
                        className={`h-[18px] w-[18px] rounded-full border-2 border-white/40 ${CHAT_TYPES[kind].dot} ${visibleKinds.includes(kind) ? 'opacity-100' : 'opacity-40'}`}
                    />
                ))}
            </div>

            <div ref={logRef} className="min-h-0 flex-1 overflow-y-auto px-[10px] pt-[8px] text-[13px] leading-5" role="log" aria-live="polite">
                {loading && <p className="text-slate-400">履歴を読み込み中...</p>}
                {visibleTimeline.map((item) => {
                    if (item.kind === 'guide') return <p key={'guide-'+item.id} className="text-amber-900">{item.text}</p>;
                    if (item.kind === 'notice') {
                        return <p key={'notice-'+item.notice.id} className="text-amber-900">
                            <button type="button" className="text-left hover:underline" onClick={() => openNotice(item.notice)}>［通知］{item.notice.message}</button>
                        </p>;
                    }
                    if (item.kind === 'system') {
                        return item.content === 'intro' ? (
                            <p key={`system-${item.id}`} className="break-words text-red-600">
                                チャットの使い方については/help と入力してください
                            </p>
                        ) : (
                            <div key={`system-${item.id}`} className="break-words text-red-600" aria-label="チャットの使い方">
                                <p>チャットの使い方</p>
                                <p>入力欄の左で送り先を選びます。</p>
                                <p>「叫ぶ」は現在地を1段目に数え、選んだ範囲の村人に届きます。</p>
                                <p>発言の末尾の返信アイコンを押すと、その相手に個人チャットを送れます。名前を押すと村民手帳が開きます。</p>
                                <p>右上のAll／色ボタンで表示種類を切り替えられます。本文は最大{CHAT_MESSAGE_LIMIT}文字です。</p>
                            </div>
                        );
                    }

                    const message = item.message;
                    const kind = messageKind(message.type);
                    const sender = message.sender_user_name || `ユーザー${message.user_id}`;
                    // ウィスパーは送信者なら宛先、受信者なら送信元を表示する。
                    const isSentDirect = kind === 'direct' && message.user_id === user?.id;
                    const partner = isSentDirect
                        ? message.recipient_user_name
                            || (message.recipient_user_id !== null ? `ユーザー${message.recipient_user_id}` : '不明なユーザー')
                        : sender;
                    // DMは画面に表示されている「相手」、それ以外は発言者を返信先にする。
                    // 同名のユーザーにも正しく届くよう、公開IDとユーザーIDを組み合わせて確認する。
                    const replyTextId = isSentDirect ? message.recipient_user_text_id : message.sender_user_text_id;
                    const replyUserId = isSentDirect ? message.recipient_user_id : message.user_id;
                    // 公開ID不明の旧履歴と、自分自身への返信は操作不可（サーバーも自己DMを拒否）。
                    const canReply = !!user && !isSending && !!replyTextId && replyUserId !== null && replyUserId !== user.id;
                    return (
                        <p key={message.id} data-incoming-dm={kind === 'direct' && message.recipient_user_id === user?.id ? message.id : undefined}
                            className={`break-words ${CHAT_TYPES[kind].color}`}>
                            {kind === 'nearby' && <span>［叫ぶ・{message.type === 7 ? 3 : 6}マス］</span>}
                            {user?.village_id && replyUserId != null ? (
                                <button
                                    type="button"
                                    onClick={() => openProfile(replyUserId)}
                                    title={`${partner}の村民手帳を開く`}
                                    aria-label={`${partner}の村民手帳を開く`}
                                    className="cursor-pointer font-medium text-inherit transition-opacity duration-150 hover:opacity-60 focus-visible:opacity-60 focus-visible:underline active:opacity-40"
                                >
                                    {formatSender(kind, partner)}
                                </button>
                            ) : (
                                <span className="font-medium">{formatSender(kind, partner)}</span>
                            )}
                            ：{message.message}
                            {canReply && <button type="button" title={`${partner}に個人チャットで返信`}
                                aria-label={`${partner}に個人チャットで返信`}
                                onClick={() => selectRecipient({id:replyUserId, name:partner, text_id:replyTextId})}
                                className="ml-0.5 inline-flex size-5 items-center justify-center rounded align-middle text-stone-500 hover:bg-stone-200/60 hover:text-stone-700 focus-visible:text-stone-700">
                                <svg aria-hidden="true" viewBox="0 0 24 24" className="size-3" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
                                    <path d="m10 5-7 6 7 6M3 11h10a7 7 0 0 1 7 7"/>
                                </svg>
                            </button>}
                        </p>
                    );
                })}
            </div>

            {error && <p role="alert" className="px-[8px] py-[2px] text-[12px] text-red-600">{error}</p>}
            {destination === 'direct' && (recipient ? (
                <div className="flex items-center gap-2 px-2 pt-1 text-[13px] text-orange-800">
                    <span className="truncate">{recipient.name}（@{recipient.text_id}）</span>
                    <button type="button" aria-label="宛先を変更" disabled={isSending}
                        onClick={() => { dispatch({ type: 'address', recipient: null }); setError(null); }}>×</button>
                </div>
            ) : <ChatRecipientLookup onSelect={selectRecipient} />)}
            <form onSubmit={send} className="flex min-w-0 gap-[5px] border-t border-white/20 px-[8px] py-[8px]">
                <select aria-label="チャットの送り先" value={destination} disabled={!user || isSending}
                    onChange={(event) => {
                        dispatch({ type: 'select', destination: event.target.value as ChatDestination });
                        setError(null);
                    }}
                    className="rounded border border-amber-300 bg-amber-50 px-1 text-[13px] text-amber-950">
                    <option value="village">村</option>
                    <option value="global">全体</option>
                    <option value="direct">個人</option>
                    <option value="shout_3">叫ぶ（3マス）</option>
                    <option value="shout_6">叫ぶ（6マス）</option>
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
                    className={`min-w-0 flex-1 rounded border border-slate-300/80 px-[5px] py-[5px] text-[13px] text-slate-600 outline-none focus:border-slate-400/60 ${!user ? 'cursor-not-allowed placeholder:text-red-400 bg-slate-200' : 'bg-white/50'}`}
                />
                {user && (
                    <span id="chat-message-length" className={`shrink-0 self-center whitespace-nowrap text-xs tabular-nums ${overLimit ? 'font-semibold text-red-700' : 'text-slate-600'}`}>
                        {inputLength} / {CHAT_MESSAGE_LIMIT}
                    </span>
                )}
                <button
                    type="submit"
                    disabled={!canWrite || inputLength === 0 || overLimit || isSending}
                    className="rounded px-[10px] py-[5px] bg-blue-400 text-white text-[14px] disabled:cursor-not-allowed disabled:bg-slate-400/80"
                >
                    {isLocating ? '位置情報を取得中' : isSending ? '送信中' : destination === 'global'
                        ? '全体に送信' : isShoutDestination(destination) ? '叫ぶ' : '送信'}
                </button>
            </form>
        </section>
    );
}
