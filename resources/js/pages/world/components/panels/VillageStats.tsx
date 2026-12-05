import type { ReactNode } from 'react';

type Props = { level: number; residents: number; stationed: number };

function Stat({ label, value, children }: { label: string; value: number; children: ReactNode }) {
    return (
        <div title={label} className="flex items-center justify-center gap-1.5">
            <dt>
                <span className="sr-only">{label}</span>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round"
                    strokeLinejoin="round" aria-hidden="true" className="size-5">{children}</svg>
            </dt>
            <dd className="text-sm font-semibold tabular-nums text-stone-800">{value}</dd>
        </div>
    );
}

/** 精霊樹・村人・妖精を小さな紋章で区別し、読み上げとマウスオーバーには元の項目名を残す。 */
export default function VillageStats({ level, residents, stationed }: Props) {
    return (
        <dl className="grid grid-cols-3 divide-x divide-amber-800/15 py-1">
            <Stat label="精霊樹のレベル" value={level}>
                <g className="text-[#537447]">
                    <path fill="#dce8c5" d="M5.4 15.3a3.6 3.6 0 0 1-1-7 4.4 4.4 0 0 1 4.4-4.5 4 4 0 0 1 7.3.5 4.2 4.2 0 0 1 4 4.2 3.5 3.5 0 0 1-1.5 6.8Z" />
                    <path d="M12 9v11m-4-9 4 3 4-4m-7 11 3-2 3 2" />
                </g>
            </Stat>
            <Stat label="村人" value={residents}>
                <g className="text-[#90653b]">
                    <circle cx="10" cy="8" r="3.2" fill="#f0dbb8" />
                    <path d="M3.5 20v-2a6.5 6.5 0 0 1 13 0v2Z" fill="#f0dbb8" />
                    <path d="M16.5 5.5a2.8 2.8 0 0 1 0 5.5m1 2a5 5 0 0 1 3.5 4.8V20h-2" />
                </g>
            </Stat>
            <Stat label="駐屯中の妖精" value={stationed}>
                <g className="text-[#80628a]">
                    <path fill="#ece0ef" d="M10 13C5 13 2 9 2 4c4 .8 7.2 3.6 8.5 7.2m3 0C15 7.6 18 4.8 22 4c0 5-3 9-8 9M9 14c-3 .2-5.4 2.2-5.7 5 2.8.2 5.1-1.1 6.5-3m4.4 0c1.4 1.9 3.7 3.2 6.5 3-.3-2.8-2.7-4.8-5.7-5" />
                    <circle cx="12" cy="7" r="2" fill="currentColor" stroke="none" />
                    <path d="m12 10-2.2 7h4.4Zm0 7v4" fill="currentColor" />
                </g>
            </Stat>
        </dl>
    );
}
