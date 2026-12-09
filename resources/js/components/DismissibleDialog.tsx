import { useRef, type ComponentPropsWithRef, type MouseEvent, type PointerEvent } from 'react';

function onBackdrop(event: MouseEvent<HTMLDialogElement>) {
    if (event.target !== event.currentTarget) return false;
    const {left, right, top, bottom} = event.currentTarget.getBoundingClientRect();
    return event.clientX < left || event.clientX >= right || event.clientY < top || event.clientY >= bottom;
}

/** 背景タップも Esc と同じ cancel 処理に通し、各画面の送信中ガードを共有する。 */
export default function DismissibleDialog(props: ComponentPropsWithRef<'dialog'>) {
    const startedOutside = useRef(false);
    if ('closedBy' in HTMLDialogElement.prototype) return <dialog {...props} closedby="any" />;

    // closedby 未対応のブラウザでも、内側から外へのドラッグやスクロールで閉じない。
    function pointerDown(event: PointerEvent<HTMLDialogElement>) {
        startedOutside.current = event.isPrimary && event.button === 0 && onBackdrop(event);
    }
    function click(event: MouseEvent<HTMLDialogElement>) {
        const dismiss = startedOutside.current && onBackdrop(event);
        startedOutside.current = false;
        if (!dismiss) return;
        event.stopPropagation();
        const dialog = event.currentTarget;
        if (dialog.dispatchEvent(new Event('cancel', {cancelable: true}))) dialog.close();
    }
    return <dialog {...props} onPointerDown={pointerDown} onPointerCancel={() => { startedOutside.current = false; }} onClick={click} />;
}
