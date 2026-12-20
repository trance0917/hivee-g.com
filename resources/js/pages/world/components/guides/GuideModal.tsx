import DismissibleDialog from '@/components/DismissibleDialog';
import { useId, useRef, useState, type PropsWithChildren } from 'react';
import PanelFrame from '../panels/PanelFrame';
import GuideIcon from './GuideIcon';

/** 配置は呼び出し元が決め、開閉とフレームは各ガイドで共用する。 */
export default function GuideModal({ title, children }: PropsWithChildren<{ title: string }>) {
    const dialog = useRef<HTMLDialogElement>(null);
    const dialogId = useId();
    // 進捗や画像はガイドを開いた時だけ取得し、次の表示では取り直す。
    const [open, setOpen] = useState(false);

    return (
        <>
            <button type="button" aria-label={`${title}を開く`} aria-haspopup="dialog" aria-controls={dialogId}
                sound-effect="click-1" onClick={() => { setOpen(true); dialog.current?.showModal(); }}
                className="group grid size-11 place-items-center rounded-full focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-600">
                <span className="grid size-7 place-items-center rounded-full border border-[#d4b77c] bg-[#473b30] shadow-sm">
                    <GuideIcon className="size-[18px] text-[#d4b77c] transition-colors group-hover:text-white group-focus-visible:text-white" />
                </span>
            </button>
            <DismissibleDialog id={dialogId} ref={dialog} aria-label={title} onClose={() => setOpen(false)}
                className="m-auto max-h-[96dvh] w-[min(96vw,34rem)] border-0 bg-transparent p-4 backdrop:bg-white/25 backdrop:backdrop-blur-[4px]">
                <PanelFrame scrollBody title={title} onClose={() => dialog.current?.close()}>
                    {/* 長文や画像は本文内でスクロールさせ、閉じるボタンを手元に残す。 */}
                    <div className="space-y-4 px-3 pb-3 text-sm leading-7 sm:px-5 [&_img]:mx-auto [&_img]:h-auto [&_img]:max-w-full">
                        {open && children}
                    </div>
                </PanelFrame>
            </DismissibleDialog>
        </>
    );
}
