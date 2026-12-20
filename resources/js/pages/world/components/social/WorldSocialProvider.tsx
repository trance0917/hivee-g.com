import {useCallback, useEffect, useRef, useState, type ReactNode} from 'react';
import axios from 'axios';
import {LIVE_NOTICE, SocialContext, type Notice} from './worldSocial';
import {worldBrowserNotice, OPEN_DIRECT_CHAT} from './browserNotices';
import {deliverAccountNotice} from '../settings/notificationPreferences';
import ResidentBook from './ResidentBook';
import NotificationInbox from './NotificationInbox';
import {useModerationSession, type ReportTarget} from './userModeration';

type Screen = {kind:'profile'; id:number; reportTarget?:ReportTarget} | {kind:'inbox'} | null;
export default function WorldSocialProvider({userId, onResult, onEditProfile, children}: {
    userId?:number; onResult:(id:number)=>void; onEditProfile:()=>void; children:ReactNode;
}) {
    // 手帳・通常チャット・討伐部屋は同じ本人のミュート設定を参照する。
    useModerationSession(userId);
    const [screen, setScreen] = useState<Screen>(null);
    const [unread, setUnread] = useState(0);
    const [newest, setNewest] = useState<Notice | null>(null);
    const revision = useRef(0);
    const [error,setError] = useState('');
    const updateUnread = useCallback(async () => {
        if (!userId) return;
        const version = ++revision.current;
        try {
            const {data} = await axios.get('/api/world/notifications/unread',{loadingScope:false});
            if (version === revision.current) setUnread(data.unread_count);
        } catch { /* 次の購読・フォーカス・ベル操作で同期する。 */ }
    },[userId]);
    useEffect(()=>{
        if (!userId) return;
        let active = true;
        const session = new AbortController();
        const seen = new Set<number>();
        const channel = 'notifications.user.'+userId;
        const sync = () => { if (active) void updateUnread(); };
        window.Echo.private(channel).listen('.notification.created',(notice:Notice)=>{
            if (!active || seen.has(notice.id)) return;
            seen.add(notice.id);
            if (seen.size > 256) seen.delete(seen.values().next().value!);
            setNewest(notice);
            void deliverAccountNotice(userId, worldBrowserNotice(notice), session.signal);
            sync();
            window.dispatchEvent(new CustomEvent(LIVE_NOTICE,{detail:{userId,notice}}));
        }).subscribed(sync);
        sync();
        window.addEventListener('focus',sync);
        return ()=>{active=false;session.abort();revision.current++;window.Echo.leave(channel);window.removeEventListener('focus',sync);};
    },[userId,updateUnread]);
    const read = useCallback(async (ids:number[])=>{
        if (!ids.length) return;
        await axios.put('/api/world/notifications/read',{ids},{loadingScope:false});
        await updateUnread();
    },[updateUnread]);
    const readAll = async () => {
        const version = ++revision.current;
        const {data} = await axios.put<{read_at:string; unread_count:number}>('/api/world/notifications/read-all', {}, {loadingScope:false});
        if (revision.current === version) setUnread(data.unread_count);
        else await updateUnread();
        return data.read_at;
    };
    useEffect(() => {
        if (!userId || !('serviceWorker' in navigator)) return;
        const handleWorkerMessage = (event: MessageEvent) => {
            const data = event.data;
            if (data?.type === 'world:check-foreground') {
                event.ports[0]?.postMessage(data.owner === userId && document.visibilityState === 'visible' && document.hasFocus());
                return;
            }
            if (data?.type !== 'world:notice-click' || data.owner !== userId) return;
            if (data.kind === 'direct') {
                setScreen(null);
                window.dispatchEvent(new Event(OPEN_DIRECT_CHAT));
            } else if (data.kind === 'return' && Number.isSafeInteger(data.expeditionId)) {
                setScreen(null);
                onResult(data.expeditionId);
                void read([data.id]).catch(() => void updateUnread());
            } else if (data.kind === 'follow' || data.kind === 'village_level') {
                setScreen({kind:'inbox'});
            }
        };
        navigator.serviceWorker.addEventListener('message', handleWorkerMessage);
        return () => navigator.serviceWorker.removeEventListener('message', handleWorkerMessage);
    }, [userId, onResult, read, updateUnread]);
    const openProfile = (id:number, reportTarget?:ReportTarget)=>{setError('');setScreen({kind:'profile', id, reportTarget});};
    const openInbox = ()=>{setError('');setScreen({kind:'inbox'});};
    async function openNotice(notice:Notice) {
        try {
            if (!notice.read_at) await read([notice.id]);
            if (notice.target?.kind === 'user') openProfile(notice.target.id);
            else if (notice.target?.kind === 'result') { setScreen(null); onResult(notice.target.id); }
            else openInbox();
        } catch {openInbox();setError('通知を既読にできませんでした。もう一度お試しください。');}
    }
    return <SocialContext.Provider value={{unread,openProfile,openInbox,openNotice}}>
        {children}
        {/* 村民手帳の表示対象が変わったら選択中の妖精や入力内容を引き継がない。 */}
        {screen?.kind==='profile' && userId && <ResidentBook key={`resident-book-${screen.id}`} id={screen.id} viewer={userId} reportTarget={screen.reportTarget} onUser={openProfile} onEditProfile={onEditProfile} close={()=>setScreen(null)}/>}
        {screen?.kind==='inbox' && userId && <NotificationInbox newest={newest} unread={unread} error={error} read={read} readAll={readAll} open={openNotice} close={()=>setScreen(null)}/>}
    </SocialContext.Provider>;
}
