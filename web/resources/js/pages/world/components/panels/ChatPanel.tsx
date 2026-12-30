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
import {useReadDirectMessages, useRoomReads} from './useReadDirectMessages';
import {useChatPreferences} from './useChatPreferences';
import {ChatReactions, ReactionBar} from './ChatReactions';
import {MentionPicker, type Villager} from './MentionPicker';
import ChatRecipientLookup from './ChatRecipientLookup';
import {useChatLocation} from './useChatLocation';
import { chatError } from './chatError';
import { CHAT_MESSAGE_LIMIT, chatComposerReducer, chatMessageLength, initialComposer, makeChatPayload, type ChatRecipient } from './chatComposer';
import { useUser } from '@/stores/useInitialDataStore';
import { ChatHelp, ChatLauncher, ChatWindow, ChatPortrait, type ChatHudProps } from './ChatHud';
import { BOSS_LINE, HISTORY_LIMIT, addBossAppearance, chatByline, latestBossAppearance, latestChatMessage, matchesChatVillage, receivedTimeline, replaceChatHistory, tabTimeline, trimTimeline, previewText, type BossAppearance, type ChatMessage, type TimelineItem } from './chatMessages';
import { RoomTabs, RoomHeader, RoomList, ChooseRoom } from './ChatRooms';
import { OPEN_BOSS_CHAT, roomsFor, roomKey, roomLabel, roomTab, roomTimeline, mergeRaidHistory, directPartner, personalRoom, bossMessage, hiddenParams,
    markUnread, readKey, type Room, type ChatTab, type RoomDirectory, type BossPost } from './chatRoomState';
import {useChatDirectory} from './useChatDirectory';
import {useBossChat} from '../bosses/BossChat';
import {when} from '../bosses/state';
import type {Trip} from '../expeditions/types';
import './ChatPanel.css';

type ChatHistoryResponse = {
    messages: ChatMessage[];
    unread_direct_ids: number[];
    direct_partners?: ChatRecipient[];
};

type Props = ChatHudProps & {trips:Trip[]};
type Sheet = 'filter' | 'choose' | 'switch' | 'mention' | null;

export default function ChatPanel(props: Props) {
    const user = useUser();
    const scope = useId();
    // アカウントまたは所属村が替わったら、前の下書きや受信履歴を引き継がない。
    return <PanelLoadingScope.Provider value={scope}>
        <ChatSession key={`${user?.id}:${user?.village_id}`} {...props} user={user} />
    </PanelLoadingScope.Provider>;
}

function ChatSession({ mode, onModeChange, user, trips }: Props & {user: ReturnType<typeof useUser>}) {
    const map = useWorldMapController();
    const isVisible = mode === 'open';
    // 送信中はフレーム、履歴の取得中は本文だけに表示し、続けて別タブを選べるようにする。
    const loadingScope = useContext(PanelLoadingScope);
    const [tab, setTab] = useState<ChatTab>('all');
    const [recent, setRecent] = useState<Partial<Record<ChatTab,string>>>({});
    const [sheet, setSheet] = useState<Sheet>(null);
    const [partners, setPartners] = useState<ChatRecipient[]>([]);
    const [mention,setMention] = useState<Villager|null>(null);
    // 共有するのは絞り込みだけ。本文や下書き・参加権限を端末の永続領域に保存しない。
    const {hidden, loaded:settingsReady, failure:settingsFailure, sync:syncPreferences, toggle:toggleRoom} =
        useChatPreferences(user?.id,user?.village_id);
    const [applied, setApplied] = useState(hidden);
    // チェックを続けて切り替えても履歴取得は一覧を閉じた時にまとめる。
    useEffect(()=>{ if (sheet !== 'filter') setApplied(hidden); },[sheet, hidden]);
    const exclusions = hiddenParams(applied);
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
    const [isSending, setIsSending] = useState(false);
    const [isLocating, setIsLocating] = useState(false);
    const submission = useRef<AbortController | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [fetching, setLoading] = useState(true);
    const [fetchError, setHistoryError] = useState<string | null>(null);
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
    const receiveBossLines = useCallback((lines:ChatMessage[])=>{
        if (!lines.length) return;
        setTimeline(previous=>replaceChatHistory(previous, 'boss', lines, new Set(), ()=>false));
    }, []);
    const applyDirectory = useCallback((data:RoomDirectory, history:boolean)=>{
        syncPreferences(data.hidden);
        const keys = new Set([...data.plazas.map(p=>'plaza:'+p.village_id), ...data.bosses.map(b=>'boss:'+b.id)]);
        dispatch({type:'prune', keys});
        setTimeline(rows=>rows.filter(row=>row.kind !== 'message' || ![9,BOSS_LINE].includes(row.message.type)
            || keys.has(roomKey(row.message))));
        if (history) receiveBossLines(data.boss_messages.map(line=>bossMessage(line,line.event_id)));
    }, [receiveBossLines, syncPreferences]);
    const {directory, refresh, waiting, failure, changed} = useChatDirectory(user?.id,user?.village_id ?? null,trips,isVisible,exclusions.bosses,mutedKey,applyDirectory);
    const home = user?.village_id ? (user.village?.display_name || '所属村') : null;
    // ミュート対象の発言は除外済み。自分からの送信控えと手動で確認した宛先は利用できる。
    const rooms = roomsFor(home, directory, partners, !!user, when);
    const byKey = new Map(rooms.map(room=>[room.key, room]));
    const choices = rooms.filter(r=>roomTab(r.kind) === tab);
    // 退出後に別の村や討伐へ勝手に宛先を切り替えない。「すべて」では送信先を持たない。
    const room = tab === 'all' ? undefined : byKey.get(recent[tab] ?? (tab === 'direct' ? '' : choices[0]?.key));
    const key = room?.key ?? '';
    const destination = room?.kind;
    const filter = destination ?? (tab === 'direct' ? 'direct' : null);
    const hiddenHistory = !filter ? exclusions.chat : undefined;
    useLayoutEffect(()=>{
        // 初めて開いた部屋も固定する。途中で先頭の並びが変わっても別室へ送らない。
        if (key && !recent[tab]) setRecent(old=>({...old,[tab]:key}));
    },[key, tab, recent]);
    const roomId = destination === 'village' ? user?.village_id : room?.id;
    const bossId = destination === 'boss' && !room?.busy && isVisible && ready ? roomId : undefined;
    const raid = useBossChat(bossId, logRef, retry, receiveBossLines, refresh);
    const {addLive} = raid;
    const historyError = destination === 'boss' ? raid.error : fetchError;
    const loading = destination === 'boss' ? !!bossId && !raid.lines && !raid.error : fetching;
    const input = composer.drafts[key] ?? '';
    const inputLength = chatMessageLength(input);
    const overLimit = inputLength > CHAT_MESSAGE_LIMIT;
    const canWrite = !!user && !!room && !room.busy && (destination !== 'direct' || !!room.recipient?.text_id)
        && (destination !== 'boss' || !!raid.lines && !raid.error);
    // 「すべて」を読むだけでは位置情報を求めない。公開の「近く（通常）」を選んだときだけ有効。
    const normalSelected = destination === 'normal';
    const location = useChatLocation(user?.id, isVisible && normalSelected);
    const choose = (target:Room) => {
        const group = roomTab(target.kind);
        setRecent(old=>({...old,[group]:target.key}));
        setTab(group);
        setSheet(null);
        setError(null);
    };
    const switchTab = (next:ChatTab) => {
        setSheet(next === tab && !sheet && room && (choices.length>1 || tab === 'direct') ? 'switch' : null);
        if (next === 'plaza' || next === 'boss') refresh();
        if (next === 'direct' && tab !== next) setRecent(old=>({...old,direct:undefined}));
        if (next === 'public' && tab !== next) setRecent(old=>({...old,public:'global'}));
        setTab(next);
        setError(null);
    };
    // 縮小中と「すべて」は本文を伏せ、個人の相手を選んだ窓で自分宛の行が見えてから既読にする。
    const reading = !!user && ready && !changed && !loading && !historyError && isVisible && !sheet && !helpOpen && !room?.busy;
    const readIds = useReadDirectMessages(logRef, reading && destination === 'direct');
    // 「すべて」や縮小時は未読を残し、専用の部屋で見えた行だけを既読にする。
    const readingRoom = reading && room && ['village','plaza','boss'].includes(room.kind)
        ? readKey(key,user?.village_id) : undefined;
    const roomReads = useRoomReads(logRef,user?.id,readingRoom,readingRoom ? directory?.reads[readingRoom] ?? 0 : 0);
    const inputRef = useRef<HTMLInputElement>(null);
    const nextSystemId = useRef(0);

    // 同じ発言が送信結果・配信・履歴に含まれても、本文と未読はIDごとに1件だけ残す。
    const receiveMessage = useCallback((message: ChatMessage) => {
        pending.current?.ids.add(message.id);
        const partner = directPartner(message, user?.id);
        if (partner) setPartners(prev=>[partner,...prev.filter(p=>p.id !== partner.id)]);
        setTimeline(previous => {
            if (previous.some(row => row.kind === 'message' && row.message.id === message.id)) return previous;
            return replaceChatHistory(previous, null, [message], new Set(), ()=>false);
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
        const showDirect = () => {
            setRecent(old=>({...old,direct:undefined}));
            setTab('direct');
            setSheet(null);
            setError(null);
        };
        const showBoss = (event:Event) => {
            const id = (event as CustomEvent<number>).detail;
            setRecent(old=>({...old,boss:'boss:'+id}));
            setTab('boss');
            setSheet(null);
            setError(null);
            refresh();
        };
        window.addEventListener(OPEN_BOSS_CHAT, showBoss);
        window.addEventListener(OPEN_DIRECT_CHAT, showDirect);
        window.addEventListener(LIVE_NOTICE, noticeReceived);
        window.addEventListener(PROFILE_MESSAGE, messageSent);
        return () => {
            window.removeEventListener(DESTINATION_GUIDE, guide);
            window.removeEventListener(OPEN_BOSS_CHAT, showBoss);
            window.removeEventListener(OPEN_DIRECT_CHAT, showDirect);
            window.removeEventListener(LIVE_NOTICE, noticeReceived);
            window.removeEventListener(PROFILE_MESSAGE, messageSent);
        };
    }, [user?.id, receiveMessage, refresh]);

    // 個人の会話を開くまで新着の目印を残す。メール用の既読処理は従来どおり。
    const unread = ready ? unreadIds.filter(id => !readIds.has(id)).length : 0;
    const showDirectDot = unread > 0 || (ready && newDirect !== null && !muted.has(newDirect));
    useEffect(() => {
        if (destination === 'direct' && roomId === newDirect && isVisible && !loading && !historyError) setNewDirect(null);
    }, [destination, roomId, isVisible, loading, historyError, newDirect]);
    // システム案内は全フィルターで表示し、チャット投稿と同じ場所でスクロールさせる。
    const mixed = settingsReady ? roomTimeline(received, user?.id, byKey, hidden) : [];
    const selected = room ? roomTimeline(received, user?.id, byKey, hidden, room) : mixed;
    const visibleTimeline = destination === 'boss'
        ? (room?.busy || !ready || raid.error && !raid.lines ? [] : mergeRaidHistory(selected, raid.lines ?? [], muted))
        : tabTimeline(selected, filter);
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
    }, [key, sheet, isVisible, ready, restoreLatest]);

    useLayoutEffect(() => {
        const log = logRef.current;
        if (log && followLatest.current) log.scrollTop = log.scrollHeight;
    }, [timeline, loading, raid.lines]);

    useEffect(() => {
        let active = true;
        const controller = new AbortController();
        let userChannel: string | null = null;
        const echo = window.Echo;
        // 復帰・再接続で受け損ねた発言と参加先を取り直す。購読そのものは部屋ごとに増やさない。
        const sync = () => {
            if (!active || document.hidden) return;
            refresh();
            retryHistory();
        };
        document.addEventListener('visibilitychange', sync);
        window.addEventListener('online', sync);

        const receive = (message: ChatMessage) => {
            // 更新前のキューに残る旧形式の発言は通常として表示しない。
            if (!active || ![1, 2, 3, 4, 9].includes(message.type)) return;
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
        // DM・所属村・交流・討伐・通常を同じ個人チャンネルで受信。配信先の判定はサーバーで行う。
        if (user) {
            userChannel = `chat.user.${user.id}`;
            const personal = echo.private(userChannel);
            let subscribed = false;
            personal.subscribed(()=>{
                if (subscribed) sync();
                subscribed = true;
            });
            // 別端末での移籍・駐屯解除や設定変更も、同じ個人チャンネルから同期する。
            personal.listen('.chat-rooms-changed', ()=>{ if (active) refresh(); });
            personal.listen('.boss-chat-message', (line:BossPost)=>{
                if (!active || !line.event_id || !line.id) return;
                const message = bossMessage(line, line.event_id);
                addLive(message);
                receiveMessage(message);
                if (line.until && !line.user_id) refresh();
            });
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
            document.removeEventListener('visibilitychange', sync);
            window.removeEventListener('online', sync);
            controller.abort();
            submission.current?.abort();
            echo.leave('chat.global');
            if (userChannel) echo.leave(userChannel);
        };
    }, [user?.id, user?.village_id, receiveMessage, refresh, addLive]);

    // タブを連打しても、古い応答が後から画面を上書きしない。購読や送信処理は切断しない。
    useLayoutEffect(() => {
        if (!ready || filter === 'boss') return;
        const controller = new AbortController();
        const incoming = {ids: new Set<number>(), direct: new Set<number>()};
        pending.current = incoming;
        setLoading(true);
        setHistoryError(null);
        axios.get<ChatHistoryResponse>('/api/chat/messages', {
            params: {filter: filter ?? 'all', hidden:hiddenHistory, village_id:filter === 'plaza' ? roomId : undefined,
                user_id:filter === 'direct' ? roomId : undefined}, loadingScope: false, signal: controller.signal,
        }).then(({data}) => {
            if (controller.signal.aborted) return;
            const history = data.messages.filter(m => matchesChatVillage(m, user?.village_id));
            // 討伐は別の履歴API。個人と交流も、今取得した一室だけを差し替える。
            setTimeline(previous => replaceChatHistory(previous, filter, history, incoming.ids,
                m=>m.type !== BOSS_LINE && (!filter || (key ? roomKey(m, user?.id) === key : m.type === 4))));
            if (data.direct_partners) {
                const contacts = data.direct_partners;
                setPartners(prev=>{
                    const known = new Map(prev.map(person=>[person.id,person]));
                    for (const person of contacts) known.set(person.id,person);
                    for (const m of history) {
                        const person = directPartner(m,user?.id);
                        if (person && !known.has(person.id)) known.set(person.id,person);
                    }
                    return [...known.values()];
                });
            }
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
    }, [filter, key, roomId, ready, mutedKey, retry, user?.id, user?.village_id, hiddenHistory]);

    const selectRecipient = (person: ChatRecipient) => {
        setPartners(prev=>[person,...prev.filter(p=>p.id !== person.id)]);
        choose(personalRoom(person));
        window.requestAnimationFrame(() => inputRef.current?.focus());
    };

    const callVillager = (villager:Villager) => {
        const village = byKey.get('village');
        if (!village || isSending) return;
        choose(village);
        setMention(villager);
        window.requestAnimationFrame(()=>inputRef.current?.focus());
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

        if (!room) return;
        const payload = makeChatPayload({...composer, destination:room.kind, recipient:room.recipient ?? null, roomId, mentionId:mention?.id});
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
            if (payload.type === 'boss') {
                await raid.post(payload.event_id, payload.message, controller.signal, loadingScope);
            } else {
                const { data } = await axios.post<{ message: ChatMessage }>('/api/chat/send', {
                    ...payload,
                    ...(locationId && {location_id: locationId}),
                }, { loadingScope, signal: controller.signal });
                if (!controller.signal.aborted && matchesChatVillage(data.message, user?.village_id)) receiveMessage(data.message);
            }
            if (controller.signal.aborted) return;
            // 自分で送信したときは新しい発言に戻る。配信が先着した場合も同じ。
            followLatest.current = true;
            if (payload.type === 'village') setMention(null);
            dispatch({ type: 'clear', key });
        } catch (err) {
            // 測位・通信・バリデーションのエラーからそのまま再送できる。
            if (!controller.signal.aborted) {
                const moved = destination === 'village' && axios.isAxiosError(err) && err.response?.status === 409;
                if (moved || destination === 'plaza' || destination === 'boss') refresh();
                setError(moved ? '所属村が変わったため送信しませんでした。' : chatError(err));
            }
        } finally {
            submission.current = null;
            if (!controller.signal.aborted) {
                setIsLocating(false);
                setIsSending(false);
            }
        }
    };

    // 表示フィルターの変更で送り先や編集中の下書きは変えない。
    if (changed) return <button type="button" className="fixed bottom-4 left-4 rounded bg-amber-50 p-2 text-sm"
        onClick={()=>window.location.reload()}>所属が変わりました。再読み込み</button>;
    if (!isVisible) {
        // 表示中のタブを問わず最新の1件を残す。アイコンだけのときは本文を描画しない。
        const latest = mode === 'mini' ? latestChatMessage(mixed) : undefined;
        const latestRoom = latest && byKey.get(roomKey(latest, user?.id));
        const boss = mode === 'mini' ? latestBossAppearance(mixed) : undefined;
        // 送信日時は履歴に残し、縮小欄と会話の見出しでは種類と相手の名前を優先する。
        const preview = boss ? {
            kind: 'boss' as const, label: 'ボス出現', isSentDirect: false,
            partner: boss.name + 'が出現', body: boss.place,
        } : latest && latestRoom && {
            ...chatByline(latest, user?.id), label:roomLabel(latestRoom),
            body:previewText(latest),
        };
        return <ChatLauncher mode={mode} unread={unread} preview={preview} onModeChange={onModeChange}
            onPreview={() => {
                if (boss) switchTab('all');
                else if (latestRoom) choose(latestRoom);
                onModeChange('open');
            }} />;
    }

    const choosing = tab !== 'all' && !room;
    const unreadByPartner = new Set(received.flatMap(row=>row.kind === 'message' && row.message.type === 4
        && row.message.recipient_user_id === user?.id && unreadIds.includes(row.message.id) && !readIds.has(row.message.id)
        ? [row.message.user_id] : []));
    const marked = markUnread(rooms,received,directory,user?.id,roomReads);
    const unreadTabs = new Set(marked.filter(r=>r.unread).map(r=>roomTab(r.kind)));
    const list = (sheet === 'switch' || (!sheet && choosing) ? marked.filter(r=>roomTab(r.kind)===tab) : marked).map(entry=>
        entry.kind === 'direct' && entry.id && unreadByPartner.has(entry.id)
            ? {...entry,scope:'未読あり · '+entry.scope} : entry);
    const closeSheet = () => { if (!sheet && choosing) switchTab('all'); else setSheet(null); };
    const unavailable = tab === 'boss' ? '参加中の討伐はありません。終了から6時間で閉室します。'
        : tab === 'plaza' ? '所属村か、妖精が駐屯している村で交流できます。' : '入村すると村チャットが使えます。';

    return <>
        <ChatWindow onModeChange={onModeChange} onRestore={restoreLatest} onHelp={() => setHelpOpen(true)}
            onDismissSheet={sheet ? closeSheet : undefined} filters={
            <RoomTabs tab={tab} onTab={switchTab} directDot={showDirectDot} unreadTabs={unreadTabs} filtering={sheet === 'filter'}
                onFilter={()=>setSheet(sheet === 'filter' ? null : 'filter')} />
        }>
            {failure && <p role="alert" className="px-2 text-xs">{failure} <button type="button" className="underline" onClick={refresh}>再試行</button></p>}
            {settingsFailure && <p role="alert" className="px-2 text-xs text-red-700">{settingsFailure}</p>}
            {sheet === 'mention' ? <MentionPicker hex={user.village.hex_id} owner={user.id} select={callVillager} close={closeSheet}/> :
            !sheet && choosing && tab !== 'direct' && !choices.length ?
                <p className="chat-timeline">{!user ? 'ログインして会話に参加できます。' : waiting ? '参加先を確認中…' : unavailable}</p>
                : sheet || choosing ? <>
                {!sheet && recent[tab] && <p role="status" className="px-2 text-xs">前の会話は利用できません。別の会話を選んでください。</p>}
                {tab === 'direct' && historyError && <p role="alert">{historyError} <button type="button" onClick={retryHistory}>再試行</button></p>}
                <RoomList rooms={list} activeKey={sheet === 'switch' ? room?.key : undefined} hiddenKeys={hidden}
                    onSelect={choose} onToggle={sheet === 'filter' ? toggleRoom : undefined} onClose={closeSheet} drafts={composer.drafts}/>
                {user && sheet !== 'filter' && (tab === 'direct' || sheet === 'choose') &&
                    <ChatRecipientLookup onSelect={selectRecipient} />}
            </> : <>
            {room && <RoomHeader room={room} onSwitch={choices.length > 1 || tab === 'direct' ? ()=>setSheet('switch') : undefined}/>}
            <ChatReactions owner={user?.id} mutedKey={mutedKey}>
            <div ref={logRef} className="chat-timeline" role="log" aria-live="polite"
                onScroll={({currentTarget: log}) => {
                    followLatest.current = log.scrollHeight - log.clientHeight - log.scrollTop <= 4;
                }}>
                {((ready && loading) || (!ready && !muteError)) && <p className="text-slate-400">履歴を読み込み中...</p>}
                {historyError && <p role="alert">{historyError} <button type="button" className="underline" onClick={retryHistory}>再試行</button></p>}
                {!ready && muteError && <p role="alert">{muteError}
                    <button type="button" className="underline" onClick={()=>void useUserModeration.getState().refresh()}>再試行</button>
                </p>}
                {bossId && raid.older && <button type="button" className="underline" disabled={raid.loadingOlder}
                    onClick={()=>{ followLatest.current=false; void raid.older?.(); }}>前の発言</button>}
                {!loading && ready && !historyError && !visibleTimeline.length && <p className="text-stone-500">
                    {room?.busy ? '戦闘結果を集計中です。しばらくお待ちください。' : '表示する会話はありません。'}</p>}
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
                    const target = byKey.get(roomKey(message, user?.id));
                    if (!target) return null;
                    // 取得済みの行にも即座に反映する。討伐のシステム発言には手帳を付けない。
                    if (message.type === BOSS_LINE && !message.user_id) return <p key={message.id} className="text-amber-800">
                        {!room && <button type="button" className="chat-room-link" onClick={()=>choose(target)}>{roomLabel(target)}</button>} {message.message}
                    </p>;
                    const { kind, partner, label, isSentDirect } = chatByline(message, user?.id);
                    // DMは画面に表示されている「相手」、それ以外は発言者を返信先にする。
                    // 同名のユーザーにも正しく届くよう、公開IDとユーザーIDを組み合わせて確認する。
                    const replyTextId = isSentDirect ? message.recipient_user_text_id : message.sender_user_text_id;
                    const replyUserId = isSentDirect ? message.recipient_user_id : message.user_id;
                    // 公開ID不明の旧履歴と、自分自身への返信は操作不可（サーバーも自己DMを拒否）。
                    const canReply = !!user && !isSending && !!replyTextId && replyUserId !== null && replyUserId !== user.id;
                    return (
                        <div key={message.id} data-incoming-dm={destination === 'direct' && kind === 'direct' && message.recipient_user_id === user?.id && unreadIds.includes(message.id) ? message.id : undefined}
                            data-room-post={readingRoom && message.user_id !== user?.id ? Math.abs(message.id) : undefined}
                            className="chat-line" data-kind={kind} data-sent={isSentDirect} title={label}>
                            {!room && <button type="button" className="chat-room-link" onClick={()=>choose(target)}>{roomLabel(target)}</button>}
                            <ChatPortrait name={partner} url={isSentDirect ? message.recipient_avatar_url : message.sender_avatar_url}/>
                            <div className="min-w-0">
                                <div className="chat-byline">
                                    {/* 発言の種類・個人の送受信は色分けし、読み上げにも残す。 */}
                                    <span className="sr-only">{label} </span>
                                    {user?.village_id && replyUserId != null ? (
                                        <button type="button" onClick={() => openProfile(replyUserId,
                                            // 自分が送った個人宛の控えを相手の発言として扱わない。
                                            !isSentDirect && message.user_id !== user.id
                                                ? {source:kind === 'boss' ? 'boss' : 'chat',message_id:Math.abs(message.id)} : undefined)}
                                            title={`${partner}の村民手帳を開く`} aria-label={`${partner}の村民手帳を開く`}>{partner}</button>
                                    ) : <strong>{partner}</strong>}
                                    {kind === 'village' && message.user_id !== user?.id && <button type="button"
                                        className="chat-mention" disabled={isSending} aria-label={partner+'に村で呼びかける'}
                                        onClick={()=>callVillager({id:message.user_id,name:partner})}>@</button>}
                                </div>
                                {message.mention && <strong className="chat-address" data-mine={message.mention.id===user?.id}>
                                    @{message.mention.name}{message.mention.id===user?.id && '（あなた宛て）'}
                                </strong>}
                                {room ? <p>{message.message}</p> :
                                    <button type="button" className="chat-line-body" onClick={()=>choose(target)}>
                                        {previewText(message)}
                                    </button>}
                                {(kind !== 'direct' || destination === 'direct') && <ReactionBar message={message}/>}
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
            </ChatReactions>

            {error && <p role="alert" className="px-[8px] py-[2px] text-[12px] text-red-600">{error}</p>}
            {normalSelected && <div className="chat-location" role="status">
                <span>{!user ? '通常チャットにはログインが必要です。' : location.error ||
                    (location.ready ? '通常 · GPS利用中（半径5マス）' : '通常 · 現在地を確認中…')}</span>
                {location.error && <button type="button" onClick={location.retry}>再試行</button>}
                {user && <button type="button" disabled={isSending} onClick={() => {
                    setRecent(prev=>({...prev, public:'global'}));
                    switchTab('all');
                }}>GPSを停止</button>}
            </div>}
            {!room ? <ChooseRoom onClick={()=>setSheet('choose')}/> :
            <form onSubmit={send} className="chat-compose">
                <span className="chat-room-to" data-kind={room.kind}>送信先　{room.to}
                    {destination === 'village' && user?.village?.hex_id &&
                        <button type="button" className="chat-mention" disabled={isSending} onClick={()=>setSheet('mention')}>@ 宛先</button>}
                    {destination === 'village' && mention && <button type="button" disabled={isSending}
                        className="chat-mention" aria-label="メンションを外す" onClick={()=>setMention(null)}>@{mention.name} ×</button>}
                </span>
                <input
                    ref={inputRef}
                    type="text"
                    value={user ? input : ''}
                    onChange={(event) => dispatch({ type: 'edit', key, text: event.target.value })}
                    placeholder={!user ? 'ログインしてチャットを送信' : canWrite ? 'メッセージを入力'
                        : destination === 'direct' ? 'この相手には送信できません' : '参加状況を確認中…'}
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
            </form>}
            </>}
        </ChatWindow>
        {helpOpen && <ChatHelp close={() => setHelpOpen(false)}/>}
    </>;
}
