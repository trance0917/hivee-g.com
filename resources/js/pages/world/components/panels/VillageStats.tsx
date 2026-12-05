import { useId, useState, type ReactNode } from 'react';
import VillageRoster, { type RosterKind } from './VillageRoster';

type Props = { hex: string; residents: number; stationed: number; ownStationed: string };

function Stat({ label, value, unit, children, expanded, onClick, controls }: {
    label: string; value: number; unit: string; children: ReactNode; expanded: boolean; onClick: () => void; controls: string;
}) {
    return (
        <button type="button" aria-expanded={expanded} aria-controls={controls} onClick={onClick}
            className={`flex min-h-12 items-center gap-2 rounded border px-2 py-1 text-left focus-visible:outline-2 focus-visible:outline-amber-700
                ${unit === '人' ? 'border-amber-800/25 hover:bg-amber-100 aria-expanded:bg-amber-100' : 'border-purple-800/20 hover:bg-purple-100 aria-expanded:bg-purple-100'}`}>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round"
                strokeLinejoin="round" aria-hidden="true" className="size-5">{children}</svg>
            <span className="flex-1"><span className="block text-xs text-stone-600">{label}</span>
                <strong className="tabular-nums">{value.toLocaleString('ja-JP')}<small className="ml-0.5">{unit}</small></strong></span>
            <span className="text-xs text-stone-500" aria-hidden="true">{expanded ? '▴' : '▾'}</span>
        </button>
    );
}

/** 村人と妖精を紋章と件数で区別し、各ボタン全体で一覧を切り替える。 */
export default function VillageStats({ hex, residents, stationed, ownStationed }: Props) {
    const [open, setOpen] = useState<RosterKind | null>(null);
    const listId = useId();
    const toggle = (kind: RosterKind) => setOpen(current => current === kind ? null : kind);
    return <>
        <div className="grid grid-cols-2 gap-1.5 py-1">
            <Stat label="村人" value={residents} unit="人" controls={listId} expanded={open === 'residents'} onClick={() => toggle('residents')}>
                <g className="text-[#90653b]">
                    <circle cx="10" cy="8" r="3.2" fill="#f0dbb8" />
                    <path d="M3.5 20v-2a6.5 6.5 0 0 1 13 0v2Z" fill="#f0dbb8" />
                    <path d="M16.5 5.5a2.8 2.8 0 0 1 0 5.5m1 2a5 5 0 0 1 3.5 4.8V20h-2" />
                </g>
            </Stat>
            <Stat label="駐屯中の妖精" value={stationed} unit="体" controls={listId} expanded={open === 'fairies'} onClick={() => toggle('fairies')}>
                <g className="text-[#80628a]">
                    <path fill="#ece0ef" d="M10 13C5 13 2 9 2 4c4 .8 7.2 3.6 8.5 7.2m3 0C15 7.6 18 4.8 22 4c0 5-3 9-8 9M9 14c-3 .2-5.4 2.2-5.7 5 2.8.2 5.1-1.1 6.5-3m4.4 0c1.4 1.9 3.7 3.2 6.5 3-.3-2.8-2.7-4.8-5.7-5" />
                    <circle cx="12" cy="7" r="2" fill="currentColor" stroke="none" />
                    <path d="m12 10-2.2 7h4.4Zm0 7v4" fill="currentColor" />
                </g>
            </Stat>
        </div>
        <div id={listId} hidden={!open}>
            {open && <VillageRoster key={open === 'fairies' ? open + ownStationed : open} kind={open} hex={hex} />}
        </div>
    </>;
}
