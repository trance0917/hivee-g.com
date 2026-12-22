import { useEffect, useId, useRef, useState } from 'react';

export type TerrainBonus = { code: string; name: string; count: number; percent: number };

/** 開村前の確認と村詳細に同じ地形別内訳を表示する。補正値はサーバーで確定した相対率。 */
export default function TerritoryBonuses({ bonuses }: { bonuses: TerrainBonus[] }) {
    const [open, setOpen] = useState(false);
    const guideId = useId();
    const guide = useRef<HTMLDivElement>(null);
    // パネルの末尾で開いたときも、説明がスクロール領域の下に隠れないようにする。
    useEffect(() => {
        if (open) guide.current?.scrollIntoView({ block: 'nearest' });
    }, [open]);

    return (
        <section className="mt-3 border-t border-amber-800/20 pt-2 text-sm">
            {/* 地形別に共通の倍率を並べ、戦闘と抽選で何に効くかを分けて示す。 */}
            <h3 className="flex items-center gap-0.5 font-semibold text-emerald-950">
                周囲の土地と地形ボーナス
                {bonuses.length > 0 && <button type="button" aria-label="地形ボーナスの説明"
                    aria-expanded={open} aria-controls={guideId} onClick={() => setOpen(value => !value)}
                    onKeyDown={event => {
                        if (open && event.key === 'Escape') {
                            event.preventDefault();
                            event.stopPropagation();
                            setOpen(false);
                        }
                    }}
                    className="grid size-8 shrink-0 place-items-center rounded text-amber-800 hover:bg-amber-100/60 focus-visible:outline-amber-800">
                    <span aria-hidden="true" className="grid size-4 place-items-center rounded-full border border-current text-xs leading-none">?</span>
                </button>}
            </h3>
            {bonuses.length ? <>
                <ul className="my-2 grid grid-cols-[repeat(auto-fit,minmax(min(132px,100%),1fr))] gap-1.5">
                    {bonuses.map(terrain => <li key={terrain.code} className="flex items-center justify-between gap-1 border-l-2 border-[#7a976b] bg-[#ecefdf] px-2 py-1 tabular-nums">
                        <span>{terrain.name} ×{terrain.count}</span>
                        <strong className="shrink-0 text-emerald-900">＋{terrain.percent}%</strong>
                    </li>)}
                </ul>
                <div ref={guide} id={guideId} hidden={!open}
                    className="space-y-1 rounded border border-amber-300 bg-amber-50 px-3 py-2 text-xs leading-relaxed text-stone-800">
                    <p>周囲の同じ地形1マスにつき＋5％。村の外でも有効です。</p>
                    <p><strong className="text-emerald-950">レア以上の出現率</strong>　遠征・現地収穫・討伐の報酬が対象です。村独自の抽選は除きます。</p>
                    <p><strong className="text-emerald-950">ボスへの攻撃力</strong>　同じ地形に現れたボスへの1撃が強くなります。</p>
                    {/* 移動だけは途中のマスにも適用する。 */}
                    <p><strong className="text-emerald-950">移動時間</strong>　行きも帰りも、同じ地形のマスに入るたびに短縮。個人と所属村の理解度を合わせて最大80％短縮できます。</p>
                </div>
            </> : <p className="mt-1 text-stone-700">ボーナスなし</p>}
        </section>
    );
}
