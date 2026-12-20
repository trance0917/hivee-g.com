export type TerrainBonus = { code: string; name: string; count: number; percent: number };

/** 開村前の確認と村詳細に同じ地形別内訳を表示する。補正値はサーバーで確定した相対率。 */
export default function TerritoryBonuses({ bonuses }: { bonuses: TerrainBonus[] }) {
    return (
        <section className="mt-3 border-t border-amber-800/20 pt-2 text-sm">
            <h3 className="font-semibold text-emerald-950">周囲の土地とレア率ボーナス</h3>
            {bonuses.length ? <>
                <ul className="my-2 grid grid-cols-[repeat(auto-fit,minmax(min(132px,100%),1fr))] gap-1.5">
                    {bonuses.map(terrain => <li key={terrain.code} className="flex items-center justify-between gap-1 border-l-2 border-[#7a976b] bg-[#ecefdf] px-2 py-1 tabular-nums">
                        <span>{terrain.name} ×{terrain.count}</span>
                        <strong className="shrink-0 text-emerald-900">＋{terrain.percent}%</strong>
                    </li>)}
                </ul>
                <p className="text-xs leading-relaxed text-stone-700">同じ地形なら村の外でも、遠征・現地収穫・討伐でレア以上の確率が上がります。村独自の抽選は対象外です。</p>
            </> : <p className="mt-1 text-stone-700">ボーナスなし</p>}
        </section>
    );
}
