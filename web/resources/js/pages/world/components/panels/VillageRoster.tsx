import {useWorldSocial} from '../social/worldSocial';
import axios from 'axios';
import { useContext, useEffect, useState } from 'react';
import { PanelLoadingScope } from '@/stores/useApiLoading';
import CharacterName from './CharacterName';

export type RosterKind = 'residents' | 'fairies';
type Resident = { id: number; name: string; avatar_url: string | null; joined_on: string | null; is_mayor: boolean };
export type StationedFairy = { id: number; name: string; level: number; specialty: 1 | 2 };
export type FairyActions = ReadonlyMap<number, () => void>;
type Fairy = StationedFairy & { home_name: string | null; steps: number | null };
type Entry = Resident | Fairy;
type Page = { data: Entry[]; next_cursor: string | null };

function ResidentRow({ resident }: { resident: Resident }) {
    const {openProfile} = useWorldSocial();
    const [failed, setFailed] = useState(false);
    return <>
        <button type="button" onClick={() => openProfile(resident.id)} aria-label={(resident.is_mayor ? '村長 ' : '') + resident.name + 'の村民手帳を開く'}
            className="flex min-w-0 items-center gap-2 rounded text-left">
            <span aria-hidden="true" className="grid size-8 shrink-0 place-items-center overflow-hidden rounded-full bg-[#e2e8d8] text-green-950">
                {resident.avatar_url && !failed
                    ? <img src={resident.avatar_url} loading="lazy" alt="" onError={() => setFailed(true)} className="size-full object-cover" />
                    : Array.from(resident.name)[0]}
            </span>
            <span className="break-all font-semibold underline decoration-amber-700/40 underline-offset-2">{resident.name}</span>
            {/* 同名でも役職が分かるように、村長の印も手帳を開くボタンに含める。 */}
            {resident.is_mayor && <span className="shrink-0 rounded border border-amber-600/50 bg-amber-100 px-1.5 py-0.5 text-xs font-semibold text-amber-950">村長</span>}
        </button>
        <span className="ml-auto shrink-0 text-xs tabular-nums text-stone-600">{resident.joined_on
            ? <time dateTime={resident.joined_on}>{resident.joined_on.replaceAll('-', '/')}</time> : '—'}</span>
    </>;
}

// 自分の妖精は紋章も含めて押せるようにし、他の人の妖精は表示だけにする。
export function StationedFairyName({ fairy, compact = false, onOpen }: {
    fairy: StationedFairy; compact?: boolean; onOpen?: () => void;
}) {
    const name = <CharacterName name={fairy.name} specialty={fairy.specialty} level={fairy.level} hideLevel compact={compact} />;
    const style = 'inline-block max-w-full rounded' + (compact ? ' border border-purple-900/15 bg-purple-50/60 px-1.5 py-0.5 text-xs' : '');
    if (!onOpen) return <span className={style}>{name}</span>;
    return <button type="button" onClick={onOpen} aria-label={fairy.name + 'の操作を開く'} sound-effect="click-1"
        className={`${style} min-h-7 text-left hover:bg-purple-100 focus-visible:outline-2 focus-visible:outline-purple-700
            [&_span]:underline [&_span]:decoration-purple-800/40 [&_span]:underline-offset-2`}>
        {name}
    </button>;
}

function FairyRow({ fairy, onOpen }: { fairy: Fairy; onOpen?: () => void }) {
    return <>
        <div className="min-w-0">
            <StationedFairyName fairy={fairy} onOpen={onOpen} />
            <p className="ml-[30px] break-all text-xs text-stone-600">
                {fairy.home_name ?? '所属村未設定'}{fairy.steps !== null && fairy.steps > 0 && `（${fairy.steps.toLocaleString('ja-JP')}マス先）`}
            </p>
        </div>
        <strong className="ml-auto shrink-0 tabular-nums text-green-900">Lv. {fairy.level}</strong>
    </>;
}

/** 一覧を開いた時と「もっと見る」の時だけ通信する。切り替え前の応答は破棄する。 */
export default function VillageRoster({ hex, kind, fairyActions }: { hex: string; kind: RosterKind; fairyActions: FairyActions }) {
    const loadingScope = useContext(PanelLoadingScope);
    const [request, setRequest] = useState<{ cursor: string | null }>({ cursor: null });
    const [rows, setRows] = useState<Entry[]>([]);
    const [next, setNext] = useState<string | null>(null);
    const [status, setStatus] = useState<'loading' | 'ready' | 'error'>('loading');
    const residents = kind === 'residents';

    useEffect(() => {
        const controller = new AbortController();
        axios.get<Page>(`/api/villages/${encodeURIComponent(hex)}/${kind}`, {
            params: { cursor: request.cursor }, signal: controller.signal, loadingScope,
        }).then(({ data }) => {
            if (controller.signal.aborted) return;
            setRows(previous => {
                if (!request.cursor) return data.data;
                // 再駐屯で並び順が変わった妖精が次ページに現れた場合も、表示は一体につき一行。
                const page = new Map(previous.map(row => [row.id, row]));
                for (const row of data.data) page.set(row.id, row);
                return Array.from(page.values());
            });
            setNext(data.next_cursor);
            setStatus('ready');
        }).catch(() => { if (!controller.signal.aborted) setStatus('error'); });
        return () => controller.abort();
    }, [hex, kind, request, loadingScope]);

    function load(cursor: string | null) {
        setStatus('loading');
        setRequest({ cursor });
    }

    return <section className="my-1 border-y border-amber-800/15 py-1 text-sm">
        <div className="flex items-center justify-between">
            <h3 className="font-semibold">{residents ? '村人' : '駐屯中の妖精'}</h3>
            {residents && <span className="text-xs text-stone-600">入村日</span>}
        </div>
        <div className="max-h-40 overflow-y-auto overscroll-contain">
            <ul className="divide-y divide-stone-200">
                {rows.map(row => <li key={row.id} className="flex min-h-11 items-center gap-2 py-0.5">
                    {'joined_on' in row ? <ResidentRow resident={row} /> : <FairyRow fairy={row} onOpen={fairyActions.get(row.id)} />}
                </li>)}
            </ul>
            {status === 'ready' && !rows.length && <p className="py-1 text-stone-600">{residents ? '村人はまだいません。' : '駐屯中の妖精はいません。'}</p>}
            {status === 'loading' && <p role="status" className="text-xs">読み込み中…</p>}
            {status === 'error' && <p role="alert">一覧を取得できませんでした。 <button type="button" className="underline" onClick={() => load(request.cursor)}>再試行</button></p>}
            {status === 'ready' && next && <button type="button" onClick={() => load(next)} className="w-full rounded py-2 hover:bg-amber-100">もっと見る</button>}
        </div>
    </section>;
}
