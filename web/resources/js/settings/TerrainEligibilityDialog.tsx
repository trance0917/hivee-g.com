import { useEffect, useRef, useState } from 'react';
import DismissibleDialog from '@/components/DismissibleDialog';

export type TerrainDefaults = {
    code: string;
    name: string;
    // 中心・周囲ともに上書きできない地形は、サーバーの設定に合わせて表示専用にする。
    settlement_locked: boolean;
    is_developable: boolean | null;
    is_territory_eligible: boolean;
};

type Props = {
    terrains: TerrainDefaults[];
    onSave: (terrain: TerrainDefaults) => void;
    onClose: () => void;
};

/** 地形全体への変更は、選択した1マスの設定と取り違えないよう別画面で確定する。 */
export default function TerrainEligibilityDialog({ terrains, onSave, onClose }: Props) {
    const dialog = useRef<HTMLDialogElement>(null);
    const [saving, setSaving] = useState('');
    const [message, setMessage] = useState('');
    const [error, setError] = useState('');

    useEffect(() => {
        dialog.current?.showModal();
    }, []);

    async function change(terrain: TerrainDefaults) {
        const next = !terrain.is_territory_eligible;
        if (saving || !window.confirm(`地形「${terrain.name}」を村の周囲6マスに${next ? '含められる' : '含められない'}ようにしますか？\nこの地形の設定を継承する全マスに反映されます。`)) return;
        setSaving(terrain.code);
        setMessage('');
        setError('');
        try {
            // マスタの現在値も送り、別の管理者による先行変更を検出する。
            const response = await fetch(`/settings/api/terrains/${encodeURIComponent(terrain.code)}/territory`, {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json', Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
                },
                body: JSON.stringify({is_territory_eligible: next, expected_is_territory_eligible: !next}),
            });
            if (!response.ok) {
                const body = response.status === 409 ? await response.json().catch(() => null) : null;
                throw new Error(body?.message ?? '地形の設定を保存できませんでした。');
            }
            onSave(await response.json());
            setMessage(`${terrain.name}の周囲設定を「${next ? '可' : '不可'}」に変更しました。`);
        } catch (cause) {
            setError(cause instanceof Error ? cause.message : '地形の設定を保存できませんでした。');
        } finally {
            setSaving('');
        }
    }

    return <DismissibleDialog ref={dialog} aria-labelledby="territory-title" onClose={onClose}
        onCancel={event => { if (saving) event.preventDefault(); }}
        className="m-auto w-[min(95vw,36rem)] rounded-md border border-[#d8b77e] bg-[#fffaf0] text-[#513c2c] shadow-xl backdrop:bg-black/25">
        <div className="flex max-h-[90dvh] flex-col text-sm">
            <header className="px-4 pt-3 pb-2">
                <div className="flex items-center justify-between">
                    <h2 id="territory-title" className="text-base font-bold">地形ごとの周囲設定</h2>
                    <button type="button" disabled={!!saving} onClick={() => dialog.current?.close()}
                        className="min-h-11 cursor-pointer px-2 underline">閉じる</button>
                </div>
                <p>周囲6マスに含められる地形を設定します。個別指定のマス、中心拠点の可否、通行可否は変わりません。</p>
                {error && <p role="alert" className="mt-2 text-rose-800">{error}</p>}
                <p role="status" className="mt-1 text-emerald-800">{message}</p>
            </header>
            <div className="overflow-auto overscroll-contain">
                <table className="w-full text-center">
                    <thead className="sticky top-0 bg-[#f2e8d4]"><tr>
                        <th className="py-2 pl-4 text-left">地形</th><th>中心</th><th>周囲</th><th>周囲の変更</th>
                    </tr></thead>
                    <tbody>{terrains.map(t => <tr key={t.code} className="border-b border-[#ead6b0]">
                        <th scope="row" className="pl-4 text-left font-normal">{t.name}</th>
                        <td>{t.is_developable ? '可' : '不可'}</td>
                        <td className={t.is_territory_eligible ? 'text-emerald-800' : 'text-rose-800'}>{t.is_territory_eligible ? '可' : '不可'}</td>
                        <td className="py-1">{t.settlement_locked ? '不可（固定）' : <button type="button" disabled={!!saving}
                            aria-label={`${t.name}の周囲設定を${t.is_territory_eligible ? '不可' : '可'}にする`}
                            onClick={() => change(t)}
                            className="min-h-11 cursor-pointer rounded border border-[#c9a56a] px-2 whitespace-nowrap enabled:hover:bg-[#f2e8d4] disabled:opacity-60">
                            {saving === t.code ? '保存中…' : t.is_territory_eligible ? '不可にする' : '可にする'}
                        </button>}</td>
                    </tr>)}</tbody>
                </table>
            </div>
        </div>
    </DismissibleDialog>;
}
