import {useCallback, useEffect, useRef, useState, type ReactNode} from 'react';
import axios from 'axios';
import {LIVE_NOTICE, SocialContext, type Notice} from './worldSocial';
import ResidentBook from './ResidentBook';
import NotificationInbox from './NotificationInbox';

type Screen = {kind:'profile'; id:number} | {kind:'inbox'} | null;
export default function WorldSocialProvider({userId, onResult, children}: {
    userId?:number; onResult:(id:number)=>void; children:ReactNode;
}) {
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
        const seen = new Set<number>();
        const channel = 'notifications.user.'+userId;
        const sync = () => { if (active) void updateUnread(); };
        window.Echo.private(channel).listen('.notification.created',(notice:Notice)=>{
            if (!active || seen.has(notice.id)) return;
            seen.add(notice.id);
            if (seen.size > 256) seen.delete(seen.values().next().value!);
            setNewest(notice);
            sync();
            window.dispatchEvent(new CustomEvent(LIVE_NOTICE,{detail:{userId,notice}}));
        }).subscribed(sync);
        sync();
        window.addEventListener('focus',sync);
        return ()=>{active=false;revision.current++;window.Echo.leave(channel);window.removeEventListener('focus',sync);};
    },[userId,updateUnread]);
    const read = useCallback(async (ids:number[])=>{
        if (!ids.length) return;
        await axios.put('/api/world/notifications/read',{ids},{loadingScope:false});
        await updateUnread();
    },[updateUnread]);
    const openProfile = (id:number)=>{setError('');setScreen({kind:'profile', id});};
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
        {screen?.kind==='profile' && userId && <ResidentBook key={screen.id} id={screen.id} viewer={userId} onUser={openProfile} close={()=>setScreen(null)}/>}
        {screen?.kind==='inbox' && <NotificationInbox newest={newest} error={error} read={read} open={openNotice} close={()=>setScreen(null)}/>}
    </SocialContext.Provider>;
}
