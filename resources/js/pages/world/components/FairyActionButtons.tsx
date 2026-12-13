import type { ComponentPropsWithoutRef } from 'react';
import type { DestinationMode } from '../hooks/useFairyDestinations';

export const panelControlClass = 'rounded border border-amber-300/80 bg-amber-50/95 px-[7px] py-[2px] font-bold text-amber-950 shadow-sm hover:bg-white focus-visible:outline-2 focus-visible:outline-amber-700';
export const rowActionClass = 'grid size-[20px] shrink-0 place-items-center rounded border border-amber-300/80 bg-amber-50/95 text-sm leading-none font-bold text-amber-950 shadow-sm hover:bg-white focus-visible:outline-2 focus-visible:outline-amber-700 disabled:opacity-50 aria-expanded:bg-amber-200';

type ButtonProps = ComponentPropsWithoutRef<'button'>;

export function FairyActionIcon({action, className}: {action: DestinationMode | 'bag'; className?: string}) {
    if (action !== 'bag') return <span aria-hidden="true" className={className}>{action === 'harvest' ? '🌾' : '⚑'}</span>;
    return <svg aria-hidden="true" viewBox="0 0 24 24" className={className} fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
        <path d="m8 3 4 1 4-1-2 5h-4ZM9 8h6m-5 1c-2 2-6 6-6 9 0 3 4 3 8 3s8 0 8-3c0-3-4-7-6-9"/>
    </svg>;
}

export function FairyDestinationButton({mode, ...props}: ButtonProps & {mode: DestinationMode}) {
    const harvest = mode === 'harvest';
    // 地図上の丸いボタンと同じく、停止中は絵文字もグレーにする。
    return <button type="button" {...props} className={panelControlClass + ' whitespace-nowrap text-sm disabled:grayscale disabled:cursor-not-allowed disabled:opacity-45'}>
        <FairyActionIcon action={mode}/> {harvest ? '採集に行く' : '駐屯地を移動する'}
    </button>;
}

export function HarvestBagButton({name, hasItems, ...props}: ButtonProps & {name: string; hasItems: boolean}) {
    const label = name + 'の収穫バッグ';
    return <button type="button" {...props} className={rowActionClass + (hasItems ? '' : ' grayscale opacity-50')}
        aria-label={label} title={hasItems ? label : 'バッグは空です'}>
        <FairyActionIcon action="bag" className="size-[14px]"/>
    </button>;
}
