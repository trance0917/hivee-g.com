import {useEffect, useState} from 'react';
import {browserPermission, noticesEnabled, setNoticesEnabled, testBrowserNotice} from './browserNotices';

export default function BrowserNoticeSetting({owner}: {owner:number}) {
    const [permission, setPermission] = useState(browserPermission);
    const [enabled, setEnabled] = useState(() => noticesEnabled(owner));
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [feedback, setFeedback] = useState('');
    useEffect(() => {
        const refresh = () => { setPermission(browserPermission()); setEnabled(noticesEnabled(owner)); };
        window.addEventListener('focus', refresh);
        window.addEventListener('storage', refresh);
        return () => { window.removeEventListener('focus', refresh); window.removeEventListener('storage', refresh); };
    }, [owner]);
    const on = permission === 'granted' && enabled;
    async function toggle() {
        setBusy(true);
        setError('');
        setFeedback('');
        try {
            const next = await setNoticesEnabled(owner, !on);
            setEnabled(next);
            if (!on && !next && browserPermission() === 'default') setError('通知を許可すると有効になります。');
        } catch { setError('通知を設定できませんでした。もう一度お試しください。'); }
        finally { setPermission(browserPermission()); setBusy(false); }
    }
    async function testNotification() {
        setBusy(true);
        setError('');
        setFeedback('');
        try {
            await testBrowserNotice(owner);
            setFeedback('ブラウザがテスト通知を受け付けました。表示されない場合は、端末の通知設定と集中モードを確認してください。');
        } catch {
            setError('テスト通知を送れませんでした。ブラウザのサイト設定で通知の許可を確認してください。');
        } finally {
            setPermission(browserPermission());
            setBusy(false);
        }
    }
    const hint = !window.isSecureContext ? 'この接続では通知を利用できません。HTTPSでワールドを開いてください。'
        : permission === 'unsupported' ? 'このブラウザ環境は端末への通知に対応していません。'
        : permission === 'denied' ? 'ブラウザのサイト設定で、Hiveeの通知を許可してください。'
        : 'ワールドが手前にある間はゲーム内でお知らせします。別のタブやアプリを見ている間は、この端末に通知します。';
    return <div className="mb-2 border-b border-amber-200 pb-3">
        <div className="flex items-center justify-between gap-2"><strong>この端末のブラウザ通知</strong>
            <button type="button" role="switch" aria-label="ブラウザ通知" aria-checked={on}
                disabled={busy || permission === 'unsupported' || permission === 'denied'} onClick={toggle}
                className="rounded border border-amber-700/50 px-3 py-1 aria-checked:bg-green-800 aria-checked:text-white disabled:opacity-50">
                {on ? 'オン' : 'オフ'}</button></div>
        <p className="mt-1 text-xs text-stone-600">{hint}</p>
        {on && <button type="button" disabled={busy} onClick={testNotification}
            className="mt-2 rounded border border-amber-700/50 px-3 py-1 text-sm disabled:opacity-50">テスト通知を送る</button>}
        {feedback && <p role="status" className="mt-1 text-xs text-stone-600">{feedback}</p>}
        {error && <p role="alert">{error}</p>}
    </div>;
}
