import {useState} from 'react';
import ResidentAvatar, {type Member} from '../social/ResidentAvatar';
import {useUserModeration} from '../social/userModeration';

export default function MutedUsers({owner}: {owner:number}) {
    const {ownerId, ready, users, busy, error, loading, refresh, setMuted} = useUserModeration();
    const [feedback, setFeedback] = useState('');
    const [failure, setFailure] = useState('');

    // 手帳やチャットと同じ状態を参照し、アカウント切り替え中は前の利用者の一覧を出さない。
    if (ownerId !== owner || (!ready && !error)) return <p role="status">ミュート一覧を読み込み中…</p>;

    async function unmute(user: Member) {
        setFailure('');
        setFeedback('');
        try {
            await setMuted(user.id, false);
            setFeedback(user.name + 'のミュートを解除しました。');
        } catch { setFailure(user.name + 'のミュートを解除できませんでした。もう一度お試しください。'); }
    }
    return <section aria-label="ミュート一覧" className="space-y-3">
        <p className="text-xs leading-5 text-stone-700">ミュートすると、その人のチャットが非表示になります。相手には通知されません。追加は相手の村民手帳の「…」から行えます。</p>
        {error && <p role="alert">{error} <button type="button" className="underline" disabled={loading} onClick={() => void refresh()}>再読み込み</button></p>}
        {failure && <p role="alert" className="text-red-800">{failure}</p>}
        {feedback && <p role="status" className="text-green-900">{feedback}</p>}
        {ready && (users.length ? <ul className="divide-y divide-amber-900/15 border-y border-amber-900/15">
            {users.map(user => <li key={user.id} className="flex items-center gap-2 py-2">
                <ResidentAvatar person={user}/>
                <div className="min-w-0 flex-1 break-all">
                    <p>{user.name}</p>
                    {user.text_id && <p className="text-xs text-stone-600">@{user.text_id}</p>}
                </div>
                <button type="button" disabled={busy.has(user.id)} aria-label={user.name + 'のミュートを解除'}
                    className="min-h-10 shrink-0 rounded border border-amber-900/30 px-3 text-[#60482e] hover:bg-amber-100/60 disabled:opacity-50"
                    onClick={() => void unmute(user)}>{busy.has(user.id) ? '解除中…' : '解除'}</button>
            </li>)}
        </ul> : <p>ミュート中の村民はいません。</p>)}
    </section>;
}
