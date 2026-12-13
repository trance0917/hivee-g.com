import axios from 'axios';
import {useEffect, useRef, useState, type PointerEvent} from 'react';

const size = 256;
const clamp = (value: number) => Math.max(0, Math.min(1, value));

type Props = {
    label: string;
    src: string | null;
    removable: boolean;
    round?: boolean;
    saveImage: (image: Blob | null) => Promise<void>;
};

export default function ThumbnailEditor({label, src, removable, round = false, saveImage}: Props) {
    const shape = round ? 'rounded-full' : 'rounded';
    const thumbnailSize = round ? 'size-16' : 'size-20';
    // プロフィールと村旗で操作の大きさと削除リンクの濃さを揃える。
    const button = 'rounded border border-amber-800/30 px-2 py-1 text-xs hover:bg-amber-50 disabled:opacity-50';
    const [source, setSource] = useState<File | null>(null);
    const [image, setImage] = useState<HTMLImageElement | null>(null);
    const [position, setPosition] = useState({x: 0.5, y: 0.5});
    const [zoom, setZoom] = useState(1);
    const [busy, setBusy] = useState(false);
    const [action, setAction] = useState<'idle' | 'choose' | 'delete'>('idle');
    const [message, setMessage] = useState('');
    const input = useRef<HTMLInputElement>(null);
    const canvas = useRef<HTMLCanvasElement>(null);
    const drag = useRef<{x: number; y: number; startX: number; startY: number} | null>(null);

    useEffect(() => {
        if (!source) return;
        const url = URL.createObjectURL(source);
        const next = new Image();
        next.onload = () => { setImage(next); setPosition({x: 0.5, y: 0.5}); setZoom(1); };
        next.onerror = () => { setSource(null); setMessage('この画像を開けませんでした。'); };
        next.src = url;
        return () => { next.onload = null; next.onerror = null; URL.revokeObjectURL(url); };
    }, [source]);

    const crop = image ? Math.min(image.naturalWidth, image.naturalHeight) / zoom : 0;
    const rangeX = image ? image.naturalWidth - crop : 0;
    const rangeY = image ? image.naturalHeight - crop : 0;
    useEffect(() => {
        const ctx = canvas.current?.getContext('2d');
        if (!image || !ctx) return;
        ctx.clearRect(0, 0, size, size);
        ctx.drawImage(image, rangeX * position.x, rangeY * position.y, crop, crop, 0, 0, size, size);
    }, [image, crop, rangeX, rangeY, position]);

    function move(e: PointerEvent<HTMLCanvasElement>) {
        if (!drag.current || busy) return;
        const scale = crop / e.currentTarget.getBoundingClientRect().width;
        const {x, y, startX, startY} = drag.current;
        setPosition({x: rangeX ? clamp(x - (e.clientX - startX) * scale / rangeX) : 0.5,
            y: rangeY ? clamp(y - (e.clientY - startY) * scale / rangeY) : 0.5});
    }

    async function save(remove: boolean) {
        if (busy) return;
        setBusy(true);
        setMessage('');
        try {
            let imageData: Blob | null = null;
            if (!remove) {
                const preview = canvas.current;
                if (!preview || !image) return;
                imageData = await new Promise<Blob | null>(resolve => preview.toBlob(resolve, 'image/png'));
                if (!imageData) throw new Error();
            }
            await saveImage(imageData);
            setSource(null);
            setImage(null);
            setAction('idle');
            setMessage(remove ? label + 'を削除しました。' : label + 'を保存しました。');
        } catch (cause) {
            setMessage(axios.isAxiosError(cause) && cause.response?.data?.message || '画像を更新できませんでした。もう一度お試しください。');
        } finally { setBusy(false); }
    }

    return <section aria-label={label} className="mb-4">
        <div className="flex flex-wrap items-center gap-3">
            {src ? <img src={src} alt={'現在の' + label} className={`${thumbnailSize} border border-amber-800/25 object-cover ${shape}`}/>
                : <span className={`grid ${thumbnailSize} place-items-center rounded border border-dashed border-amber-800/35 text-xs text-stone-500`}>未設定</span>}
            <input type="file" ref={input} hidden accept="image/png,image/jpeg,image/webp" onChange={e => {
                const file = e.target.files?.[0];
                e.target.value = '';
                if (!file) return;
                if (file.size > 16 * 1024 * 1024) { setMessage('16MB以下の画像を選んでください。'); return; }
                setMessage(''); setImage(null); setAction('idle'); setSource(file);
            }}/>
            {removable && action === 'choose' ? (
                <div role="group" aria-label={label + 'の変更'} className="flex flex-wrap items-center gap-1.5">
                    {/* サムネイルとの余白は保ち、操作ボタン同士の間隔だけを詰める。 */}
                    {/* 画像選択とキャンセルを並べ、削除は操作列の最後に置く。 */}
                    <button type="button" className={button} onClick={() => input.current?.click()}>画像を選択</button>
                    <button type="button" className={button} onClick={() => { setMessage(''); setAction('idle'); }}>キャンセル</button>
                    <button type="button" className="py-1 text-xs text-stone-500 underline hover:text-stone-700"
                        onClick={() => { setMessage(''); setAction('delete'); }}>削除</button>
                </div>
            ) : (!removable || action === 'idle') && (
                <button type="button" className={button} disabled={busy} onClick={() => {
                    setMessage('');
                    if (removable && !source) setAction('choose');
                    else input.current?.click();
                }}>画像を変更</button>
            )}
        </div>
        {source && <fieldset disabled={busy} className="mt-3 space-y-2 rounded border border-amber-800/25 p-3">
            <legend className="px-1">表示する範囲</legend>
            <canvas ref={canvas} width={size} height={size} aria-label="切り抜きプレビュー" className={'mx-auto block aspect-square w-48 max-w-full touch-none cursor-move bg-stone-200 ' + shape}
                onPointerDown={e => { e.currentTarget.setPointerCapture(e.pointerId); drag.current = {...position, startX: e.clientX, startY: e.clientY}; }}
                onPointerMove={move} onLostPointerCapture={() => { drag.current = null; }}/>
            <p className="text-center text-xs">画像をドラッグして位置を調整できます。</p>
            <label className="flex items-center gap-2 text-sm">拡大<input className="grow" type="range" min="1" max="4" step=".01" value={zoom} onChange={e => setZoom(+e.target.value)}/></label>
            {(['x', 'y'] as const).map(axis => <label key={axis} className="flex items-center gap-2 text-sm">{axis === 'x' ? '左右' : '上下'}
                <input className="grow" type="range" min="0" max="1" step=".005" value={position[axis]} disabled={!(axis === 'x' ? rangeX : rangeY)}
                    onChange={e => setPosition({...position, [axis]: +e.target.value})}/></label>)}
            <div className="flex flex-wrap gap-2"><button type="button" className={button} disabled={!image || busy} onClick={() => save(false)}>この範囲で保存</button>
                <button type="button" className={button} onClick={() => { setSource(null); setImage(null); }}>キャンセル</button></div>
        </fieldset>}
        {removable && action === 'delete' && <div className="mt-3"><p>{round ? '画像を削除して既定の画像に戻しますか？' : label + 'を削除しますか？'}</p><div className="mt-2 flex gap-2">
            <button type="button" className={button} disabled={busy} onClick={() => save(true)}>削除する</button>
            <button type="button" className={button} disabled={busy} onClick={() => { setMessage(''); setAction('idle'); }}>キャンセル</button></div></div>}
        {message && <p role="status" className="mt-2 text-sm">{message}</p>}
    </section>;
}
