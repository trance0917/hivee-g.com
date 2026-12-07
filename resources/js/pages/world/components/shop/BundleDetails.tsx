import { ItemThumbnail } from '../ItemArtwork';
import { number, type Bundle, type BundleItem } from './shopTypes';

export function availability(bundle: Bundle) {
    const parts: string[] = [];
    if (bundle.days_left !== null) parts.push('残り' + number(bundle.days_left) + '日');
    if (bundle.remaining !== null) parts.push(bundle.remaining === 0 ? '購入上限に達しました' : 'あと' + number(bundle.remaining) + '回購入可能');
    return parts.join(' · ');
}

export function BundleContents({items}: {items: BundleItem[]}) {
    return <ul aria-label="セットの中身" className="my-2 grid grid-cols-1 gap-x-4 gap-y-2 sm:grid-cols-2">
        {items.map(item => <li key={item.id} className="flex items-center gap-2 text-sm">
            <ItemThumbnail item={item} className="size-9"/>
            <span className="grow">{item.name}</span><span>× {number(item.quantity)}</span>
        </li>)}
    </ul>;
}
