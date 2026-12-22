import { useId, useState, type ReactNode } from 'react';
import VillageRoster, { type RosterKind } from './VillageRoster';
import FairyGlyph from '../FairyGlyph';
import CharacterName from './CharacterName';

export type StationedFairy = { id: number; name: string; specialty: 1 | 2; level: number };
type Props = { hex: string; residents: number | null; stationed: number; ownStationed: string; preview: StationedFairy[] };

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
export default function VillageStats({ hex, residents, stationed, ownStationed, preview }: Props) {
    // 村の中心では人数がゼロでも一覧を開ける。駐屯だけできるマスは妖精の欄を全幅で表示する。
    const [open, setOpen] = useState<RosterKind | null>(null);
    const listId = useId();
    const toggle = (kind: RosterKind) => setOpen(current => current === kind ? null : kind);
    return <>
        <div className="grid auto-cols-fr grid-flow-col gap-1.5 py-1">
            {residents !== null && <Stat label="村人" value={residents} unit="人" controls={listId} expanded={open === 'residents'} onClick={() => toggle('residents')}>
                <g className="text-[#90653b]">
                    <circle cx="10" cy="8" r="3.2" fill="#f0dbb8" />
                    <path d="M3.5 20v-2a6.5 6.5 0 0 1 13 0v2Z" fill="#f0dbb8" />
                    <path d="M16.5 5.5a2.8 2.8 0 0 1 0 5.5m1 2a5 5 0 0 1 3.5 4.8V20h-2" />
                </g>
            </Stat>}
            <Stat label="駐屯中の妖精" value={stationed} unit="体" controls={listId} expanded={open === 'fairies'} onClick={() => toggle('fairies')}>
                <g className="text-[#80628a]" fill="#ece0ef"><FairyGlyph /></g>
            </Stat>
        </div>
        {open !== 'fairies' && preview.length > 0 && <ul aria-label="駐屯している妖精の名前" className="mb-1 flex flex-wrap items-center gap-1">
            {preview.map(fairy => <li key={fairy.id} className="rounded border border-purple-900/15 bg-purple-50/60 px-1.5 py-0.5 text-xs">
                <CharacterName name={fairy.name} specialty={fairy.specialty} level={fairy.level} hideLevel compact />
            </li>)}
            {stationed > preview.length && <li><button type="button" onClick={() => setOpen('fairies')} className="px-1 text-xs text-purple-900 underline">ほか{(stationed - preview.length).toLocaleString('ja-JP')}体</button></li>}
        </ul>}
        <div id={listId} hidden={!open}>
            {open && <VillageRoster key={open === 'fairies' ? open + ownStationed : open} kind={open} hex={hex} />}
        </div>
    </>;
}
