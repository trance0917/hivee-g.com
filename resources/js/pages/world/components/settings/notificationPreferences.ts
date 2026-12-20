import axios from 'axios';
import {browserPermission, deliverBrowserNotice, noticesEnabled, type BrowserNotice} from '../social/browserNotices';

export type Preferences = {
    push_enabled: boolean;
    push_direct: boolean;
    push_return: boolean;
    push_follow: boolean;
    push_village_level: boolean;
    email_enabled: boolean;
    email_notices: boolean;
    email_direct: boolean;
    email_return: boolean;
    email_follow: boolean;
    email_village_level: boolean;
};
export type NotificationSettings = {preferences: Preferences; email_available: boolean};
export const notificationSettingsUrl = '/api/world/settings/notifications';

// 個人チャットでは非同期処理中のミュート変更も確認する。
export async function deliverAccountNotice(owner: number, notice: BrowserNotice | null, signal: AbortSignal, allowed = () => true) {
    if (!notice || signal.aborted || !noticesEnabled(owner) || browserPermission() !== 'granted') return;
    try {
        const {data} = await axios.get<NotificationSettings>(notificationSettingsUrl, {signal, loadingScope:false});
        const prefs = data.preferences;
        if (prefs.push_enabled && prefs[`push_${notice.kind}`]) {
            await deliverBrowserNotice(owner, notice, signal, allowed);
        }
    } catch { /* 端末の受信設定を確認できない場合も、ベルとチャットには届く。 */ }
}
