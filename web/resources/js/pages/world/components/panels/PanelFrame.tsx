import { useId, type PropsWithChildren, type ReactNode } from 'react';
import { LoadingSpinner } from '@/components/ApiLoading';
import { PanelLoadingScope, useApiLoading } from '@/stores/useApiLoading';

type Props = PropsWithChildren<{
    title?: string;
    heading?: ReactNode;
    help?: ReactNode;
    headerAction?: ReactNode;
    titleTooltip?: string;
    onClose?: () => void;
    isCenterDecoration?: boolean;
    loadingScope?: string;
    compactSpinner?: boolean;
    scrollBody?: boolean;
}>;

/** 各パネルでスタイルを統一するための共通枠。配置位置は親コンポーネントで決定。 */
export default function PanelFrame({ title, heading, help, headerAction, titleTooltip, onClose, isCenterDecoration = false, loadingScope, compactSpinner, scrollBody = false, children }: Props) {
    // 親が通信する場合はそのIDを受け取り、子からの通信にはContextで同じIDを渡す。
    const frameId = useId();
    const scope = loadingScope ?? frameId;
    const loading = useApiLoading(scope);
    const caption = <h2 className="min-w-0 break-words text-sm font-semibold" title={titleTooltip}>{heading ?? title}</h2>;
    return (
        <section className={`${scrollBody ? 'world-dialog-frame flex min-h-0 flex-col' : ''} relative pointer-events-auto w-full rounded-[10px] border border-amber-200/80 bg-gradient-to-b from-[rgba(255,254,250,0.8)] to-[rgba(251,248,234,0.7)] p-[5px_5px] text-slate-800 shadow-lg backdrop-blur-[4px]
            before:pointer-events-none before:absolute before:inset-[2px] before:rounded-[7px] before:border before:border-[rgba(194,159,102,0.3)] before:content-['']
        `}>
            <img className="absolute left-[-7px] top-1/2 -translate-y-1/2 w-[14px] pointer-events-none" src="/assets/images/decoration-side-1.png" alt=""/>
            <img className="absolute right-[-7px] top-1/2 -translate-y-1/2 w-[14px] pointer-events-none" src="/assets/images/decoration-side-1.png" alt=""/>

            {isCenterDecoration && (
                <img className="absolute top-[-25px] left-1/2 -translate-x-1/2 w-[70px] pointer-events-none" src="/assets/images/decoration-b-top.png" alt=""/>
            )}

            <img className="absolute bottom-[-10px] w-[100px] left-1/2 -translate-x-1/2 pointer-events-none" src="/assets/images/decoration-b-bottom.png" alt=""/>
            <img className="absolute top-[-7px] left-[-9px] w-[60px] pointer-events-none" src="/assets/images/decoration-b-corner-tl.png?" alt=""/>
            <img className="absolute right-[-7px] bottom-[-6px] w-[60px] pointer-events-none" src="/assets/images/decoration-b-corner-br.png" alt=""/>

            <PanelLoadingScope.Provider value={scope}>
                <div inert={loading} aria-busy={loading} className={`${scrollBody ? 'flex min-h-0 flex-col' : ''} ${loading ? 'opacity-80' : ''}`}>
                    {title && (
                        <header className={`mb-[10px] flex shrink-0 items-center justify-between gap-[10px] border-b border-amber-200/70 pt-[5px] pb-[8px] pl-[10px] ${help ? 'flex-wrap pr-8' : ''}`}>
                            {/* 解説を見出しに添え、狭い画面では補助操作を次の行へ送る。 */}
                            {help ? <div className="flex min-w-0 max-w-full items-center">{caption}{help}</div> : caption}
                            {headerAction}
                        </header>
                    )}

                    {onClose && (
                        <button type="button" onClick={onClose} aria-label={`${title}を閉じる`}
                            className="absolute right-[8px] top-[8px] rounded px-[5px] py-[3px] text-sm text-slate-500 hover:bg-slate-100 hover:text-slate-900">
                            ×
                        </button>
                    )}
                    {scrollBody ? <div className="mx-1 min-h-0 overflow-y-auto overscroll-contain">{children}</div> : children}
                </div>
            </PanelLoadingScope.Provider>
            {loading && (
                <div className="absolute inset-0 z-50 grid place-items-center rounded-[inherit] cursor-wait">
                    <LoadingSpinner compact={compactSpinner} />
                </div>
            )}
        </section>
    );
}
