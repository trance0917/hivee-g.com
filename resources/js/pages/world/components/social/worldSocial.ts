import { createContext, useContext } from 'react';
import type {ReportTarget} from './userModeration';

export type Notice = {
    kind?: 'return' | 'follow' | 'village_level' | null;
    id: number; message: string; notified_at: string; read_at: string | null;
    target: { kind: 'user' | 'result'; id: number } | null;
};
export const LIVE_NOTICE = 'world:live-notice';
export const PROFILE_MESSAGE = 'world:profile-message';
export const SocialContext = createContext<{
    // 発言者名を押したときだけ、その発言を手帳の通報候補にする。
    unread: number; openProfile: (id: number, reportTarget?: ReportTarget) => void; openInbox: () => void;
    openNotice: (notice: Notice) => void;
} | null>(null);
export function useWorldSocial() {
    const value = useContext(SocialContext);
    if (!value) throw new Error('WorldSocialProvider is required');
    return value;
}
