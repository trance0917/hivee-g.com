import axios from 'axios';
import {useEffect, useState} from 'react';
import ThumbnailEditor from '@/components/ThumbnailEditor';
import {useUser} from '@/stores/useInitialDataStore';
import SocialDialog from '../social/SocialDialog';
import VillageNamingDialog from '../panels/VillageNamingDialog';
import VillageRecruitment, {RecruitmentUpdated, VillagePolicy, type Recruitment, type VillagePolicyDetails} from '../panels/VillageRecruitment';
import { VILLAGE_FLAG_CHANGED } from '../../map/registeredHexLayer';

type Details = Recruitment & VillagePolicyDetails & {
    mayor_user_id: number | null;
    name: string | null;
    has_name: boolean;
    name_version: number;
    naming_action: 'name' | 'rename' | null;
    flag_url: string | null;
    flag_version: string | null;
};

export default function VillageSettings({hex, close}: {hex: string; close: () => void}) {
    const url = '/api/villages/' + encodeURIComponent(hex);
    const user = useUser();
    const [details, setDetails] = useState<Details | null>(null);
    const [revision, setRevision] = useState(0);
    const [editingName, setEditingName] = useState(false);
    const [error, setError] = useState('');
    useEffect(() => {
        const request = new AbortController();
        setError('');
        axios.get<Details>(url, {signal: request.signal, loadingScope: false})
            .then(({data}) => { if (!request.signal.aborted) setDetails(data); })
            .catch(() => { if (!request.signal.aborted) setError('村の設定を取得できませんでした。'); });
        return () => request.abort();
    }, [url, revision]);

    async function saveFlag(image: Blob | null) {
        if (!details) throw new Error();
        const version = details.flag_version;
        try {
            let result;
            if (image) {
                const form = new FormData();
                form.append('flag', image, 'flag.png');
                form.append('version', version ?? '');
                result = await axios.post(url + '/flag', form);
            } else {
                result = await axios.delete(url + '/flag', {data: {version}});
            }
            setDetails(previous => previous && {...previous, ...result.data});
            window.dispatchEvent(new Event(VILLAGE_FLAG_CHANGED));
        } catch (cause) {
            if (axios.isAxiosError(cause) && cause.response?.status === 409) setRevision(n => n + 1);
            throw cause;
        }
    }

    return <SocialDialog title="村の設定" close={close} compact>
        {error ? <p role="alert">{error} <button className="underline" onClick={() => setRevision(n => n + 1)}>再読み込み</button></p>
            : !details ? <p role="status">村の設定を読み込み中…</p> : <>
                <h3 className="mb-2 font-semibold">村旗</h3>
                <ThumbnailEditor label="村旗" src={details.flag_url} removable={!!details.flag_url} saveImage={saveFlag}/>
                <h3 className="mb-2 border-t border-amber-800/20 pt-3 font-semibold">村名</h3>
                <div className="flex flex-wrap items-center gap-3">
                    <span>{details.has_name ? details.name : '未命名'}</span>
                    {details.naming_action && <button type="button" className="rounded border border-amber-800/30 px-3 py-1.5 text-sm hover:bg-amber-50"
                        onClick={() => setEditingName(true)}>{details.has_name ? '村名を変更' : '村名を決める'}</button>}
                </div>
                <p className="mt-2 text-xs text-stone-600">{!details.has_name && !details.naming_action
                    ? '最初の村人が命名を選択中です。' : '改名は在籍30日以上の村人が行えます。命名・改名の後は、村全体で14日間変更できません。'}</p>
                {/* 村旗・村名とは編集権限が異なる。保存時にもサーバーが現在の村長を検証する。 */}
                <div className="mt-3 border-t border-amber-800/20 pt-3">
                    {user && details.mayor_user_id === user.id
                        // 同じ編集部品で、公開範囲・保存先・競合検知は募集文と村の方針に分ける。
                        ? (['policy', 'recruitment'] as const).map(kind=>
                            <VillageMessageEditor key={kind+revision} kind={kind} url={url} details={details}
                                saved={data => setDetails(previous => previous && {...previous, ...data})}
                                reload={() => {setDetails(null); setRevision(n => n + 1);}} />)
                        : <>
                            <VillagePolicy village={details} />
                            <VillageRecruitment village={details} />
                            <p className="text-xs text-stone-600">村の方針と募集メッセージは村長が編集できます。</p>
                        </>}
                </div>
                {editingName && <VillageNamingDialog hex={hex} edit={{previousName: details.has_name ? details.name : null,
                    version: details.name_version, close: () => {setEditingName(false); setRevision(n => n + 1);}}}/>}
            </>}
    </SocialDialog>;
}

/** 編集中の文と、別の端末での変更を検知するための保存済みの文を分ける。 */
function VillageMessageEditor({kind, url, details, saved, reload}: {
    kind: 'policy' | 'recruitment'; url: string; details: Details;
    saved: (data: Partial<Details>) => void; reload: () => void;
}) {
    const policy = kind === 'policy';
    const label = policy ? '村の方針' : '募集メッセージ';
    const action = policy ? '方針' : '募集文';
    const limit = policy ? 200 : 100;
    const field = policy ? 'policy_message' : 'recruitment_message';
    const [draft, setDraft] = useState(details[field] ?? '');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [conflict, setConflict] = useState(false);
    const [notice, setNotice] = useState('');
    // HTML の maxLength は絵文字を2文字と数えるので、サーバーと同じくコードポイント数で判定する。
    const message = draft.trim();
    const length = Array.from(message).length;
    const disabled = busy || conflict || length > limit || message === (details[field] ?? '');

    async function save() {
        if (disabled) return;
        setBusy(true);
        setError('');
        setNotice('');
        try {
            const {data} = await axios.put<Partial<Details>>(url + '/' + kind, {
                message: message || null, previous_message: details[field] ?? null,
            }, {loadingScope: false});
            saved(data);
            setDraft(data[field] ?? '');
            setNotice(label + (data[field] ? 'を保存しました。' : 'を削除しました。'));
        } catch (cause) {
            const response = axios.isAxiosError(cause) ? cause.response : undefined;
            setConflict(response?.status === 409 || response?.status === 403);
            setError(response?.data?.errors?.message?.[0] || response?.data?.message || label+'を保存できませんでした。');
        } finally {
            setBusy(false);
        }
    }

    return <div className="mb-3">
        <label className="block">
            <span className="font-semibold">{label}</span>
            <span className="mt-1 block text-xs text-stone-600">{policy
                ? '村の情報で、所属する村人だけに表示します。'
                : '村の情報と入村・移籍の確認画面に表示します。'}空欄で削除できます。</span>
            <textarea rows={3} value={draft} disabled={busy || conflict} aria-invalid={length > limit}
                placeholder={policy ? '今週は精霊樹に木の実を奉納しよう。参加は自由です！' : '例：夜にのんびり遊んでいます。初めての方も大歓迎！'}
                className="mt-2 block w-full resize-y rounded border border-amber-800/30 bg-white/70 p-2 text-base"
                onChange={event => {setDraft(event.target.value); setError(''); setNotice('');}} />
        </label>
        <div className="my-2 flex flex-wrap items-center justify-between gap-2">
            <span className={length > limit ? 'text-red-800' : 'text-stone-600'}>{length} / {limit}文字</span>
            {conflict ? <button type="button" className="underline" onClick={reload}>最新の内容を読み込む</button>
                : <button type="button" className="world-primary-button" disabled={disabled} onClick={save}>
                    {busy ? '保存中…' : action + (!message && details[field] ? 'を削除' : 'を保存')}
                </button>}
        </div>
        <RecruitmentUpdated at={policy ? details.policy_updated_at ?? null : details.recruitment_updated_at} />
        {notice && <p role="status" className="text-sm text-green-800">{notice}</p>}
        {error && <p role="alert" className="text-sm text-red-800">{error}</p>}
    </div>;
}
