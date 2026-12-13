import axios from 'axios';
import {useState, type FormEvent} from 'react';
import {useCharacters, useInitialDataStore, useUser} from '@/stores/useInitialDataStore';
import {toHalfWidthId} from '@/validation/publicId';
import SocialDialog from '../social/SocialDialog';
import ProfileAvatar from './ProfileAvatar';
import NotificationOptions from './NotificationOptions';

const sections = {profile:'プロフィール', fairies:'妖精のプロフィール', notifications:'通知設定'} as const;
type Section = keyof typeof sections;
const inputStyle = 'block mt-1 w-full rounded border border-amber-800/30 bg-white text-base';
const profileInputStyle = `${inputStyle} px-3 py-2`;

function changeHint(changed: boolean, days: number, availableAt?: string | null) {
    if (!changed) return null;
    const until = availableAt && new Date(availableAt);
    const locked = until && until.getTime() > Date.now();
    const message = locked ? until.toLocaleString('ja-JP', {timeZone: 'Asia/Tokyo'}) + '（日本時間）まで変更できません。' : '変更すると、その後' + days + '日間は再変更できません。';
    return <p className="mt-1 text-sm text-amber-800" role="status">{message}</p>;
}

export default function WorldSettings({close}: {close:()=>void}) {
    const user = useUser();
    const fairies = useCharacters();
    const setInitialData = useInitialDataStore(state => state.setInitialData);
    const [section, setSection] = useState<Section>('profile');
    const [name, setName] = useState<string>(user.name);
    const [textId, setTextId] = useState<string>(user.text_id ?? '');
    const [names, setNames] = useState<Record<number,string>>({});
    const [busy, setBusy] = useState(false);
    const [feedback, setFeedback] = useState('');
    const [error, setError] = useState('');
    const nameChanged = name !== user.name;
    const idChanged = toHalfWidthId(textId).toLowerCase() !== (user.text_id ?? '').toLowerCase();
    const changes = fairies.filter(f => names[f.id] !== undefined && names[f.id] !== f.name)
        .map(f => ({id:f.id, name:names[f.id]}));

    async function save(event: FormEvent) {
        event.preventDefault();
        if (busy) return;
        setBusy(true);
        setError('');
        setFeedback('');
        try {
            const profile = section === 'profile';
            const profileChanges = {
                ...(nameChanged && {name}),
                ...(idChanged && {text_id:toHalfWidthId(textId)}),
            };
            const {data} = await axios.put('/api/world/settings/' + section,
                profile ? profileChanges : {fairies:changes}, {loadingScope:false});
            setInitialData(data);
            if (profile) { setTextId(data.user.text_id); setName(data.user.name); }
            else setNames({});
            setFeedback('保存しました。');
        } catch (cause) {
            const response = axios.isAxiosError(cause) ? cause.response?.data : null;
            const first = Object.values(response?.errors ?? {}).flat()[0];
            setError(typeof first === 'string' ? first : response?.message ?? '保存できませんでした。再度お試しください。');
        } finally { setBusy(false); }
    }
    return <SocialDialog title="設定" close={close}>
        <nav aria-label="設定の種類" className="mb-4 flex flex-wrap gap-1.5">
            {(Object.keys(sections) as Section[]).map(key => <button key={key} type="button" disabled={busy}
                aria-pressed={section === key} className="rounded border border-amber-800/30 px-3 py-2 aria-pressed:bg-[#655039] aria-pressed:text-white"
                onClick={() => {setSection(key); setError(''); setFeedback('');}}>{sections[key]}</button>)}
        </nav>
        {section === 'profile' && <ProfileAvatar/>}
        {section === 'notifications' ? <NotificationOptions owner={user.id}/> : <form onSubmit={save} className="space-y-3">
            {section === 'profile' ? <>
                <label className="block">ユーザー名<input required className={profileInputStyle} value={name} onChange={e=>setName(e.target.value)}/></label>
                {changeHint(nameChanged, 14, user.name_change_available_at)}
                <label className="block">公開ID<input required className={profileInputStyle} autoCapitalize="none" spellCheck={false}
                    value={textId} onChange={e=>setTextId(e.target.value)} onBlur={()=>setTextId(toHalfWidthId(textId))}/></label>
                {changeHint(idChanged, 30, user.text_id_change_available_at)}
                <p className="text-xs text-stone-600">公開IDは半角英数字・ハイフン・アンダースコアで3〜16文字です。</p>
            </> : fairies.map(fairy => <label className="block" key={fairy.id}>{fairy.name} <small>Lv {fairy.level}</small>
                <input required className={`${inputStyle} px-2 py-1`} value={names[fairy.id] ?? fairy.name}
                    onChange={event=>setNames({...names, [fairy.id]:event.target.value})}/></label>)}
            <div>
                <button className="world-primary-button" disabled={busy || (section === 'fairies' ? !changes.length : !nameChanged && !idChanged)}>
                    {busy ? '保存中…' : '保存する'}</button>
                {feedback && <p role="status" className="mt-[3px] text-[13px]">{feedback}</p>}
            </div>
            {error && <p role="alert" className="text-red-700">{error}</p>}
        </form>}
        {section === 'profile' && <a href="/account/withdraw" className="mt-5 inline-block text-xs text-stone-600 underline">退会手続き</a>}
    </SocialDialog>;
}
