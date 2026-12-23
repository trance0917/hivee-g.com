import axios from 'axios';
import {useState, type FormEvent} from 'react';
import {useBgmPreference} from '@/audio/bgmPreference';
import ThumbnailEditor from '@/components/ThumbnailEditor';
import {useCharacters, useInitialDataStore, useUser} from '@/stores/useInitialDataStore';
import {toHalfWidthId} from '@/validation/publicId';
import {fairyAvatarUrl} from '../FairyAvatar';
import CharacterName from '../panels/CharacterName';
import SocialDialog from '../social/SocialDialog';
import ProfileAvatar from './ProfileAvatar';
import NotificationOptions from './NotificationOptions';
import MutedUsers from './MutedUsers';

const sections = {profile:'プロフィール', fairies:'妖精のプロフィール', notifications:'通知設定', bgm:'BGM', muted:'ミュート一覧'} as const;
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

// 音楽だけをその場で切り替える。プロフィールの保存操作や効果音とは独立させる。
function BgmOptions() {
    const {enabled, setEnabled} = useBgmPreference();
    return <>
        <button type="button" role="switch" aria-checked={enabled} onClick={() => setEnabled(!enabled)}
            className="flex min-h-12 w-full items-center justify-between gap-3 rounded border border-amber-800/30 bg-white/40 px-3 py-2">
            BGMを再生
            <span aria-hidden="true" className="flex items-center gap-2 font-bold">
                {enabled ? 'ON' : 'OFF'}
                <span className={`flex h-6 w-11 items-center rounded-full p-0.5 ${enabled ? 'justify-end bg-emerald-800' : 'bg-stone-500'}`}>
                    <span className="size-5 rounded-full bg-white shadow-sm"/>
                </span>
            </span>
        </button>
        <p className="mt-2 text-xs text-stone-600">設定はこのブラウザに保存されます。効果音はそのまま鳴ります。</p>
    </>;
}

export default function WorldSettings({close}: {close:()=>void}) {
    const user = useUser();
    const fairies = useCharacters();
    const setInitialData = useInitialDataStore(state => state.setInitialData);
    const [section, setSection] = useState<Section>('profile');
    const [name, setName] = useState<string>(user.name);
    const [textId, setTextId] = useState<string>(user.text_id ?? '');
    const [bio, setBio] = useState<string>(user.bio ?? '');
    // サーバーの文字数判定に合わせ、絵文字のサロゲートペアは1文字と数える。
    const bioLength = Array.from(bio.trim()).length;
    const bioChanged = bio.trim() !== (user.bio ?? '');
    const [names, setNames] = useState<Record<number,string>>({});
    const [saving, setSaving] = useState<'names' | 'avatar' | null>(null);
    const busy = saving !== null;
    const [feedback, setFeedback] = useState('');
    const [error, setError] = useState('');
    const nameChanged = name !== user.name;
    const idChanged = toHalfWidthId(textId).toLowerCase() !== (user.text_id ?? '').toLowerCase();
    const changes = fairies.filter(f => names[f.id] !== undefined && names[f.id] !== f.name)
        .map(f => ({id:f.id, name:names[f.id]}));

    async function saveFairyAvatar(id: number, image: Blob | null) {
        // 名前の保存と同時送信せず、編集中の名前は画像を更新してもそのまま残す。
        setSaving('avatar');
        setFeedback('');
        try {
            const url = `/api/world/settings/fairies/${id}/avatar`;
            const form = new FormData();
            if (image) form.append('avatar', image, 'avatar.png');
            const {data} = image ? await axios.post(url, form) : await axios.delete(url);
            const store = useInitialDataStore.getState();
            const saved = data.characters?.find((item: {id: number}) => item.id === id);
            if (data.user?.id !== user.id || store.user?.id !== user.id || !saved) throw new Error();
            // 待機中に届いた別の妖精の更新や経験値を戻さないよう、本人の該当画像だけ反映する。
            const characters = store.characters.map(f => f.id === id ? {...f, avatar_url: saved.avatar_url} : f);
            store.setInitialData({...store.initData, characters});
        } finally {
            setSaving(null);
        }
    }

    async function save(event: FormEvent) {
        event.preventDefault();
        if (busy || (section === 'profile' && bioLength > 150)) return;
        setSaving('names');
        setError('');
        setFeedback('');
        try {
            const profile = section === 'profile';
            const profileChanges = {
                ...(nameChanged && {name}),
                ...(idChanged && {text_id:toHalfWidthId(textId)}),
                ...(bioChanged && {bio:bio.trim() || null}),
            };
            const {data} = await axios.put('/api/world/settings/' + section,
                profile ? profileChanges : {fairies:changes}, {loadingScope:false});
            setInitialData(data);
            if (profile) { setTextId(data.user.text_id); setName(data.user.name); setBio(data.user.bio ?? ''); }
            else setNames({});
            setFeedback('保存しました。');
        } catch (cause) {
            const response = axios.isAxiosError(cause) ? cause.response?.data : null;
            const first = Object.values(response?.errors ?? {}).flat()[0];
            setError(typeof first === 'string' ? first : response?.message ?? '保存できませんでした。再度お試しください。');
        } finally { setSaving(null); }
    }
    return <SocialDialog title="設定" close={close}>
        <nav aria-label="設定の種類" className="mb-4 flex flex-wrap gap-1.5">
            {(Object.keys(sections) as Section[]).map(key => <button key={key} type="button" disabled={busy}
                aria-pressed={section === key} className="rounded border border-amber-800/30 px-3 py-2 aria-pressed:bg-[#655039] aria-pressed:text-white"
                onClick={() => {setSection(key); setError(''); setFeedback('');}}>{sections[key]}</button>)}
        </nav>
        {section === 'profile' && <ProfileAvatar/>}
        {/* ミュートの解除は個別に反映し、アカウント切替時は解除結果に含まれる名前も破棄する。 */}
        {section === 'muted' && <MutedUsers key={user.id} owner={user.id}/>}
        {section === 'notifications' && <NotificationOptions owner={user.id}/>}
        {section === 'bgm' && <BgmOptions/>}
        {(section === 'profile' || section === 'fairies') && <form onSubmit={save} className="space-y-3">
            {section === 'profile' ? <>
                <label className="block">ユーザー名<input required className={profileInputStyle} value={name} onChange={e=>setName(e.target.value)}/></label>
                {changeHint(nameChanged, 14, user.name_change_available_at)}
                <label className="block">公開ID<input required className={profileInputStyle} autoCapitalize="none" spellCheck={false}
                    value={textId} onChange={e=>setTextId(e.target.value)} onBlur={()=>setTextId(toHalfWidthId(textId))}/></label>
                {changeHint(idChanged, 30, user.text_id_change_available_at)}
                <p className="text-xs text-stone-600">公開IDは半角英数字・ハイフン・アンダースコアで3〜16文字です。</p>
                <div>
                    <label className="block">自己紹介
                        <textarea rows={3} value={bio} disabled={busy} onChange={e => {setBio(e.target.value); setFeedback(''); setError('');}}
                            aria-describedby="profile-bio-count" aria-invalid={bioLength > 150}
                            className={profileInputStyle + ' resize-y'} placeholder="好きな収穫物や遊ぶ時間帯など"/>
                    </label>
                    <p id="profile-bio-count" className="mt-1 flex flex-wrap justify-between gap-x-2 text-xs text-stone-600">
                        村民手帳で公開されます。
                        <span className={bioLength > 150 ? 'font-bold text-red-700' : ''}>{bioLength} / 150文字</span>
                    </p>
                </div>
            </> : <>
                <p className="text-xs text-stone-600">画像は妖精ごとに保存できます。削除すると系統別の初期画像に戻ります。</p>
                {fairies.map(fairy => <fieldset key={fairy.id} disabled={busy}
                    className="min-w-0 border-t border-[#c5a16a]/40 pt-1">
                    <legend className="max-w-full pr-2">
                        <CharacterName name={fairy.name} level={fairy.level} specialty={fairy.specialty} compact/>
                    </legend>
                    {/* 画像の選択・切り抜き・削除は既存の共通操作を使い、名前欄のラベルから切り離す。 */}
                    <div className="grid min-w-0 items-start sm:grid-cols-2 sm:gap-x-4">
                        <ThumbnailEditor round label={fairy.name + 'の画像'} src={fairyAvatarUrl(fairy)}
                            removable={!!fairy.avatar_url} saveImage={image => saveFairyAvatar(fairy.id, image)}/>
                        <label className="block min-w-0 text-xs text-stone-700">妖精の名前
                            <input required className={`${inputStyle} px-2 py-1`} value={names[fairy.id] ?? fairy.name}
                                onChange={event=>setNames({...names, [fairy.id]:event.target.value})}/>
                        </label>
                    </div>
                </fieldset>)}
            </>}
            <div>
                <button className="world-primary-button" disabled={busy || (section === 'fairies' ? !changes.length : bioLength > 150 || (!nameChanged && !idChanged && !bioChanged))}>
                    {saving === 'names' ? '保存中…' : section === 'fairies' ? '名前を保存' : '保存する'}</button>
                {feedback && <p role="status" className="mt-[3px] text-[13px]">{feedback}</p>}
            </div>
            {error && <p role="alert" className="text-red-700">{error}</p>}
        </form>}
        {section === 'profile' && <a href="/account/withdraw" className="mt-5 inline-block text-xs text-stone-600 underline">退会手続き</a>}
    </SocialDialog>;
}
