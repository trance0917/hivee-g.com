import { useState } from 'react';
import { rarities, type ItemRarity } from './itemRarity';
import './itemRarity.css';

type Props = {
    item: { code: string; category: string; image?: string };
    large?: boolean;
};

const fallbackLabels: Record<string, string> = {
    warehouse_expansion_ticket: '鍵',
    village_transfer_reset_ticket: '羽根',
};

export function ItemThumbnail({ item, className }: { item: Props['item'] & { rarity: ItemRarity }; className: string }) {
    const grade = rarities[item.rarity];
    return <span role="img" aria-label={grade.label} title={grade.label} data-rarity={item.rarity}
        className={`item-rarity-frame relative inline-grid shrink-0 place-items-center rounded border p-0.5 [&>img]:size-full [&>img]:object-contain ${grade.frame} ${className}`}>
        <ItemArtwork item={item} />
    </span>;
}

export default function ItemArtwork({ item, large = false }: Props) {
    const src = item.image ?? '/assets/images/items/' + encodeURIComponent(item.category) + '/' + encodeURIComponent(item.code) + '.webp';
    const [failedSrc, setFailedSrc] = useState('');
    if (failedSrc === src) {
        return <span className="item-art-fallback grid place-items-center text-[#92764a]" aria-hidden="true">
            {fallbackLabels[item.code] ?? '◇'}
        </span>;
    }
    return <img className={large ? 'hero' : undefined} alt="" src={src} onError={() => setFailedSrc(src)} />;
}
