import axios from 'axios';
import {useEffect, useState} from 'react';
import ThumbnailEditor from '@/components/ThumbnailEditor';
import SocialDialog from '../social/SocialDialog';
import VillageNamingDialog from '../panels/VillageNamingDialog';
import { VILLAGE_FLAG_CHANGED } from '../../map/registeredHexLayer';

type Details = {
    name: string | null;
    has_name: boolean;
    name_version: number;
    naming_action: 'name' | 'rename' | null;
    flag_url: string | null;
    flag_version: string | null;
};

export default function VillageSettings({hex, close}: {hex: string; close: () => void}) {
    const url = '/api/villages/' + encodeURIComponent(hex);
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
                {editingName && <VillageNamingDialog hex={hex} edit={{previousName: details.has_name ? details.name : null,
                    version: details.name_version, close: () => {setEditingName(false); setRevision(n => n + 1);}}}/>}
            </>}
    </SocialDialog>;
}
