import axios from 'axios';
import {useEffect, useState} from 'react';
import ThumbnailEditor from '@/components/ThumbnailEditor';
import {useUser} from '@/stores/useInitialDataStore';
import SocialDialog from '../social/SocialDialog';
import VillageNamingDialog from '../panels/VillageNamingDialog';
import VillageRecruitment, {RecruitmentUpdated, type Recruitment} from '../panels/VillageRecruitment';
import { VILLAGE_FLAG_CHANGED } from '../../map/registeredHexLayer';

type Details = Recruitment & {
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
                        ? <RecruitmentEditor key={revision} url={url} details={details}
                            saved={data => setDetails(previous => previous && {...previous, ...data})}
                            reload={() => {setDetails(null); setRevision(n => n + 1);}} />
                        : <>
                            <VillageRecruitment village={details} />
                            <p className="text-xs text-stone-600">募集メッセージは村長が編集できます。</p>
                        </>}
                </div>
                {editingName && <VillageNamingDialog hex={hex} edit={{previousName: details.has_name ? details.name : null,
                    version: details.name_version, close: () => {setEditingName(false); setRevision(n => n + 1);}}}/>}
            </>}
    </SocialDialog>;
}

/** 編集中の文と、別の端末での変更を検知するための保存済みの文を分ける。 */
function RecruitmentEditor({url, details, saved, reload}: {
    url: string; details: Recruitment; saved: (data: Recruitment) => void; reload: () => void;
}) {
    const [draft, setDraft] = useState(details.recruitment_message ?? '');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [conflict, setConflict] = useState(false);
    const [notice, setNotice] = useState('');
    // HTML の maxLength は絵文字を2文字と数えるので、サーバーと同じくコードポイント数で判定する。
    const message = draft.trim();
    const length = Array.from(message).length;
    const disabled = busy || conflict || length > 100 || message === (details.recruitment_message ?? '');

    async function save() {
        if (disabled) return;
        setBusy(true);
        setError('');
        setNotice('');
        try {
            const {data} = await axios.put<Recruitment>(url + '/recruitment', {
                message: message || null, previous_message: details.recruitment_message,
            }, {loadingScope: false});
            saved(data);
            setDraft(data.recruitment_message ?? '');
            setNotice(data.recruitment_message ? '募集メッセージを保存しました。' : '募集メッセージを削除しました。');
        } catch (cause) {
            const response = axios.isAxiosError(cause) ? cause.response : undefined;
            setConflict(response?.status === 409 || response?.status === 403);
            setError(response?.data?.errors?.message?.[0] || response?.data?.message || '募集メッセージを保存できませんでした。');
        } finally {
            setBusy(false);
        }
    }

    return <>
        <label className="block">
            <span className="font-semibold">募集メッセージ</span>
            <span className="mt-1 block text-xs text-stone-600">村の情報と入村・移籍の確認画面に表示します。空欄で削除できます。</span>
            <textarea rows={3} value={draft} disabled={busy || conflict} aria-invalid={length > 100}
                placeholder="例：夜にのんびり遊んでいます。初めての方も大歓迎！"
                className="mt-2 block w-full resize-y rounded border border-amber-800/30 bg-white/70 p-2 text-base"
                onChange={event => {setDraft(event.target.value); setError(''); setNotice('');}} />
        </label>
        <div className="my-2 flex flex-wrap items-center justify-between gap-2">
            <span className={length > 100 ? 'text-red-800' : 'text-stone-600'}>{length} / 100文字</span>
            {conflict ? <button type="button" className="underline" onClick={reload}>最新の内容を読み込む</button>
                : <button type="button" className="world-primary-button" disabled={disabled} onClick={save}>
                    {busy ? '保存中…' : !message && details.recruitment_message ? '募集文を削除' : '募集文を保存'}
                </button>}
        </div>
        <RecruitmentUpdated at={details.recruitment_updated_at} />
        {notice && <p role="status" className="text-sm text-green-800">{notice}</p>}
        {error && <p role="alert" className="text-sm text-red-800">{error}</p>}
    </>;
}
