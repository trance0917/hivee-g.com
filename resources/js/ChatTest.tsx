import { useState } from 'react';
import ChatPanel from './pages/world/components/panels/ChatPanel';
import type { ChatHudProps } from './pages/world/components/panels/ChatHud';
import { SocialContext } from './pages/world/components/social/worldSocial';
import {useModerationSession} from './pages/world/components/social/userModeration';
import {useUser} from '@/stores/useInitialDataStore';

export default function ChatTest() {
    // 通常画面と同じ受信設定でテストする。
    useModerationSession(useUser()?.id);
    // 単体確認ページでは地図や村民手帳を起動せず、連携先の操作だけを表示する。
    const [mode, setMode] = useState<ChatHudProps['mode']>('open');
    const [action, setAction] = useState('');
    return (
        <SocialContext.Provider value={{
            unread: 0,
            openInbox: () => setAction('通知'),
            openNotice: notice => setAction(notice.message),
            openProfile: id => setAction('村民手帳 #' + id),
        }}>
            <output>{action}</output>
            <ChatPanel mode={mode} onModeChange={setMode} />
        </SocialContext.Provider>
    );
}
