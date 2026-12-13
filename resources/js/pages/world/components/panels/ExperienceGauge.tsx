import type { CSSProperties, ReactNode } from 'react';
import CharacterName from './CharacterName';

const fillColors = {
    character: 'linear-gradient(180deg, #d9ba80, #b69153 32%, #a27e48 72%, #926d3b)',
    spiritTree: 'linear-gradient(180deg, #afc991, #7f9f66 32%, #5e814e 72%, #4e6d43)',
};

type Props = { name: string; level: number; percent: number; action?: ReactNode } & (
    { kind: 'character'; specialty: 1 | 2 } | { kind: 'spiritTree'; specialty?: never }
);

export default function ExperienceGauge({ name, level, percent, kind, specialty, action }: Props) {
    return (
        <div className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-1 gap-y-[3px]">
            <p className={'min-w-0 break-words font-semibold ' + (kind === 'character' ? 'col-span-full' : '')}>
                {kind === 'character' ? <CharacterName name={name} specialty={specialty} level={level} hideLevel compact /> : name}
            </p>
            {kind === 'spiritTree' && action}
            <ExperienceBar name={name} level={level} percent={percent} kind={kind}/>
            {kind === 'character' && action}
        </div>
    );
}

/** 到達判定・切り捨てはサーバーで共通化し、画面では末尾の0を含めて2桁表示する。 */
export function ExperienceBar({name, level, percent, kind}: Pick<Props, 'name' | 'level' | 'percent' | 'kind'>) {
    const percentage = `${percent.toFixed(2)}%`;
    return (
        <span className={'relative block h-[20px] overflow-hidden rounded border border-stone-300 bg-slate-500/25 ' + (kind === 'spiritTree' ? 'col-span-full' : '')}>
            {/* ブラウザーごとの塗り部分に同じ縦グラデーションを適用する。 */}
            <progress
                style={{ '--experience-fill': fillColors[kind] } as CSSProperties}
                className="block h-full w-full appearance-none border-0 bg-transparent
                    [&::-webkit-progress-bar]:bg-transparent
                    [&::-webkit-progress-value]:[background-image:var(--experience-fill)]
                    [&::-moz-progress-bar]:[background-image:var(--experience-fill)]"
                aria-label={`${name}の経験値`}
                aria-valuetext={`レベル${level}、${percentage}`}
                value={percent}
                max={100}
            />
            <span aria-hidden="true" className="pointer-events-none absolute inset-0 flex items-center justify-between gap-1 px-1.5 text-[12px] leading-none font-semibold text-amber-50 tabular-nums [text-shadow:0_1px_3px_#000000aa]">
                <span>Lv {level}</span>
                <span>{percentage}</span>
            </span>
        </span>
    );
}
