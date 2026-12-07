import {useId, useState} from 'react';

export type HuntingMastery = {personal_bps: number; village_bps: number};

function Percentage({bps}: {bps: number}) {
    return <strong className={bps >= 10000 ? 'text-emerald-700' : 'text-stone-800'}>{bps / 100}%</strong>;
}

export default function HuntingMasteryInfo({mastery}: {mastery: HuntingMastery}) {
    const [open, setOpen] = useState(false);
    const id = useId();
    return <div className="mt-2 border-t border-amber-800/15 pt-1">
        <button type="button" aria-expanded={open} aria-controls={id} onClick={() => setOpen(!open)}
            onBlur={() => setOpen(false)} onKeyDown={event => {if (event.key === 'Escape') setOpen(false);}}
            className="flex min-h-9 w-full flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded px-1 py-1 text-sm hover:bg-amber-100/60 focus-visible:outline-amber-800">
            <span className="font-semibold">狩場の理解度 <span aria-hidden="true" className="text-amber-800/70">ⓘ</span></span>
            <span className="flex flex-wrap gap-x-3 tabular-nums">
                <span>個人 <Percentage bps={mastery.personal_bps}/></span>
                <span>所属村 <Percentage bps={mastery.village_bps}/></span>
            </span>
        </button>
        <div id={id} hidden={!open} className="relative mt-1 rounded border border-amber-300 bg-amber-50 px-3 py-2 text-xs leading-relaxed text-stone-800">
            <span aria-hidden="true" className="absolute -top-1 left-8 size-2 rotate-45 border-l border-t border-amber-300 bg-amber-50"/>
            <p>理解度が高いほど、この狩場で追加の収穫を得やすくなります。個人と所属村でそれぞれ抽選します。</p>
            <p className="mt-1">妖精1体が収穫するたび、個人は1ポイント、出発時の所属村は0.2ポイント上昇します。どちらも上限は100%で、次の遠征から効果があります。</p>
        </div>
    </div>;
}
