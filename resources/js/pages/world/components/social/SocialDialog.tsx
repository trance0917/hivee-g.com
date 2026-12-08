import { useEffect, useId, useRef, type ReactNode } from 'react';
import PanelFrame from '../panels/PanelFrame';

export default function SocialDialog({title, close, children, compact = false}: {title:string; close:()=>void; children:ReactNode; compact?:boolean}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const scope = useId();
    useEffect(() => {
        const node = dialog.current;
        node?.showModal();
        return () => node?.close();
    }, []);
    return <dialog ref={dialog} aria-label={title} onCancel={event=>{event.preventDefault();close();}}
        className={`fixed inset-0 m-auto max-h-[94dvh] overflow-y-auto border-0 bg-transparent p-4 backdrop:bg-white/40 backdrop:backdrop-blur-[2px] ${compact ? 'w-[min(96vw,28rem)]' : 'w-[min(96vw,48rem)]'}`}>
        <PanelFrame title={title} onClose={close} loadingScope={scope}><div className="p-3 text-sm">{children}</div></PanelFrame>
    </dialog>;
}
