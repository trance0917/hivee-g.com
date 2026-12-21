import {useId, useState} from 'react';

export type HuntingMastery = {personal_bps: number; village_bps: number};

function Percentage({bps}: {bps: number}) {
    return <strong className={bps >= 10000 ? 'text-emerald-700' : 'text-stone-800'}>{bps / 100}%</strong>;
}

export default function HuntingMasteryInfo({mastery}: {mastery: HuntingMastery}) {
    const [open, setOpen] = useState(false);
    const id = useId();
    return <div className="mt-2 border-t border-amber-800/15 pt-1">
        {/* 数値と見出しは読み取り専用。説明の開閉とホバー表示は案内アイコンだけに限定する。 */}
        <div className="flex min-h-9 flex-wrap items-center justify-between gap-x-3 gap-y-1 px-1 py-1 text-sm">
            <span className="inline-flex items-center gap-0.5 font-semibold">狩場の理解度
                <button type="button" aria-label="狩場の理解度の説明" aria-expanded={open} aria-controls={id}
                    onClick={() => setOpen(value => !value)} onBlur={() => setOpen(false)}
                    onKeyDown={event => {if (event.key === 'Escape') setOpen(false);}}
                    className="grid size-7 place-items-center rounded text-amber-800/80 hover:bg-amber-100/60 focus-visible:outline-amber-800">
                    <span aria-hidden="true">ⓘ</span>
                </button>
            </span>
            <span className="flex flex-wrap gap-x-3 tabular-nums">
                <span>個人 <Percentage bps={mastery.personal_bps}/></span>
                <span>所属村 <Percentage bps={mastery.village_bps}/></span>
            </span>
        </div>
        <div id={id} hidden={!open} className="relative mt-1 rounded border border-amber-300 bg-amber-50 px-3 py-2 text-xs leading-relaxed text-stone-800">
            <span aria-hidden="true" className="absolute -top-1 left-[calc(6*0.875rem+1rem)] size-2 rotate-45 border-l border-t border-amber-300 bg-amber-50"/>
            <p>理解度が高いほど、この狩場で追加の収穫を得やすくなります。個人と所属村でそれぞれ抽選します。</p>
            {/* 追加収穫の抽選と移動の上限は異なる。 */}
            <p className="mt-1">このマスに入るときは、個人と所属村の理解度に地形ボーナスを足した分だけ移動時間が短くなります。短縮は最大80%です。</p>
            {/* 2つの収穫方法で育つ同じ値を、対象となる所属村の判定時点とともに案内する。 */}
            <p className="mt-1">妖精1体の収穫で、個人は＋0.8ポイント、出発時の所属村は＋0.1ポイント。</p>
            <p>現地収穫1回で、個人は＋1.2ポイント、収穫時の所属村は＋0.3ポイント。</p>
            <p className="mt-1">上限はそれぞれ100%です。次の遠征や現地収穫から効果があります。</p>
        </div>
    </div>;
}
