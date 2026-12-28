import DismissibleDialog from '@/components/DismissibleDialog';
import { useEffect, useId, useRef, type ReactNode } from 'react';
import PanelFrame from '../panels/PanelFrame';

// 入力中に開く解説は元のダイアログを残して表示する。
export default function SocialDialog({title, close, children, compact = false, headerAction, help}: {
    title:string; close:()=>void; children:ReactNode; compact?:boolean; headerAction?:ReactNode; help?:ReactNode;
}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const scope = useId();
    useEffect(() => {
        const node = dialog.current;
        node?.showModal();
        return () => node?.close();
    }, []);
    return <DismissibleDialog ref={dialog} aria-label={title} onCancel={event=>{event.preventDefault();close();}}
        className={`fixed inset-0 m-auto max-h-[94dvh] border-0 bg-transparent p-4 backdrop:bg-white/40 backdrop:backdrop-blur-[2px] ${compact ? 'w-[min(96vw,28rem)]' : 'w-[min(96vw,48rem)]'}`}>
        <PanelFrame title={title} help={help} headerAction={headerAction} scrollBody onClose={close} loadingScope={scope}><div className="p-3 text-sm">{children}</div></PanelFrame>
    </DismissibleDialog>;
}
