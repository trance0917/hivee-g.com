import axios from 'axios';
import {useEffect, useState} from 'react';
import BrowserNoticeSetting from '../social/BrowserNoticeSetting';
import {notificationSettingsUrl, type NotificationSettings, type Preferences} from './notificationPreferences';

export default function NotificationOptions({owner}: {owner:number}) {
    const [settings, setSettings] = useState<NotificationSettings | null>(null);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const [retry, setRetry] = useState(0);
    useEffect(() => {
        const controller = new AbortController();
        setError('');
        axios.get<NotificationSettings>(notificationSettingsUrl, {loadingScope:false, signal:controller.signal})
            .then(({data}) => setSettings(data))
            .catch(() => { if (!controller.signal.aborted) setError('通知設定を読み込めませんでした。'); });
        return () => controller.abort();
    }, [owner, retry]);

    async function change(key: keyof Preferences, value: boolean) {
        setBusy(true);
        setError('');
        try {
            const {data} = await axios.patch<NotificationSettings>(notificationSettingsUrl, {[key]:value}, {loadingScope:false});
            setSettings(data);
        } catch { setError('設定を保存できませんでした。もう一度お試しください。'); }
        finally { setBusy(false); }
    }
    if (!settings) return error
        ? <p role="alert">{error} <button className="underline" onClick={() => setRetry(x=>x+1)}>再読み込み</button></p>
        : <p role="status">通知設定を読み込み中…</p>;
    const prefs = settings.preferences;
    function option(key: keyof Preferences, label: string, disabled = false) {
        return <label className="flex cursor-pointer items-center justify-between gap-3 border-b border-amber-900/10 py-2">
            {label}<input className="size-4 accent-amber-800" type="checkbox" role="switch" checked={prefs[key]}
                disabled={busy || disabled} onChange={event => void change(key, event.target.checked)}/>
        </label>;
    }
    return <div className="space-y-5" aria-busy={busy}>
        <section><h3 className="font-bold">プッシュ通知</h3>
            {option('push_enabled', 'プッシュ通知を受け取る')}
            {prefs.push_enabled && <div className="mt-2 space-y-1 border-l-2 border-amber-200 pl-3">
                {option('push_return', '妖精が収穫から帰着したとき')}
                {option('push_direct', '個人チャットが届いたとき')}
                {option('push_follow', '初めてフォローされたとき')}
                {option('push_village_level', '所属村の精霊樹がレベルアップしたとき')}
                <BrowserNoticeSetting owner={owner}/>
            </div>}
        </section>
        <section><h3 className="font-bold">メール通知</h3>
            {option('email_enabled', 'メールでの通知を許可', !settings.email_available && !prefs.email_enabled)}
            {prefs.email_enabled && <div className="mt-2 border-l-2 border-amber-200 pl-3">
                {option('email_notices', '運営からのお知らせ')}
                {option('email_follow', '初めてフォローされたとき')}
                {option('email_direct', '個人チャットが届いてから30分間未読のとき')}
                {option('email_return', '妖精の帰着を10分間確認していないとき')}
                {option('email_village_level', '所属村の精霊樹がレベルアップしたとき')}
            </div>}
            {!settings.email_available && <p className="mt-1 text-xs text-stone-600">メール通知の受け取りには確認済みのメールアドレスが必要です。</p>}
        </section>
        {error && <p role="alert" className="text-red-700">{error}</p>}
    </div>;
}
