import { createContext, useContext } from 'react';

export type Notice = {
    kind?: 'return' | 'follow' | 'village_level' | null;
    id: number; message: string; notified_at: string; read_at: string | null;
    target: { kind: 'user' | 'result'; id: number } | null;
};
export const LIVE_NOTICE = 'world:live-notice';
export const PROFILE_MESSAGE = 'world:profile-message';
export const SocialContext = createContext<{
    unread: number; openProfile: (id: number) => void; openInbox: () => void;
    openNotice: (notice: Notice) => void;
} | null>(null);
export function useWorldSocial() {
    const value = useContext(SocialContext);
    if (!value) throw new Error('WorldSocialProvider is required');
    return value;
}
