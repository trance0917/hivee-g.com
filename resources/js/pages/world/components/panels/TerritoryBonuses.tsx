export type TerrainBonus = { code: string; name: string; count: number; percent: number };

/** 開村前の確認と村詳細に同じ地形別内訳を表示する。補正値はサーバーで確定した相対率。 */
export default function TerritoryBonuses({ bonuses }: { bonuses: TerrainBonus[] }) {
    return (
        <section className="mt-3 border-t border-amber-800/20 pt-2 text-sm">
            {/* 地形別に共通の倍率を並べ、戦闘と抽選で何に効くかを分けて示す。 */}
            <h3 className="font-semibold text-emerald-950">周囲の土地と地形ボーナス</h3>
            {bonuses.length ? <>
                <ul className="my-2 grid grid-cols-[repeat(auto-fit,minmax(min(132px,100%),1fr))] gap-1.5">
                    {bonuses.map(terrain => <li key={terrain.code} className="flex items-center justify-between gap-1 border-l-2 border-[#7a976b] bg-[#ecefdf] px-2 py-1 tabular-nums">
                        <span>{terrain.name} ×{terrain.count}</span>
                        <strong className="shrink-0 text-emerald-900">＋{terrain.percent}%</strong>
                    </li>)}
                </ul>
                <div className="space-y-1 text-xs leading-relaxed text-stone-700">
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
