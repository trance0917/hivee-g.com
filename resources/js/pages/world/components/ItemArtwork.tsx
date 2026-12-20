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
    // 妖怪の固有素材は旧アイテムとコードが共通なので、差し替えた絵だけ再取得する。
    const version = /^boss_(tomori|gonta|yuki|shio)_3$/.test(item.code) ? '?v=yokai1' : '';
    const src = item.image ?? '/assets/images/items/' + encodeURIComponent(item.category) + '/' + encodeURIComponent(item.code) + '.webp' + version;
    const [failedSrc, setFailedSrc] = useState('');
    // 霊晶はボス共通の加工品。小さな一覧でも結晶の輪郭と金の環が残るように描く。
    if (item.code === 'spirit_crystal' && !item.image) {
        return <svg viewBox="0 0 96 96" aria-hidden="true" className="size-full max-h-32">
            <path d="M48 4 70 29 65 66 48 89 27 65 24 31Z" fill="#bcf5f1" stroke="#4c657c" strokeWidth="2"/>
            <path d="M48 5 39 35 24 31 28 65 48 88 41 61 39 35 58 32Z" fill="#71c1dc"/>
            <path d="M48 88 58 32 69 29 65 66Z" fill="#6658b1"/>
            <path d="M39 35 58 32 54 62 48 88 40 61Z" fill="#9390f8"/>
            <path d="M48 5 39 35 25 31Z M39 35 58 32 49 44Z" fill="#f4ffff"/>
            <path d="M25 42C-24 94 109 51 77 31" fill="none" stroke="#ad7029" strokeWidth="5"/>
            <path d="M25 41C-24 93 109 50 77 30" fill="none" stroke="#ffe39b" strokeWidth="2"/>
            <path d="m70 39 3 10 9 3-9 3-3 10-3-10-9-3 9-3Z" fill="#fffae7" stroke="#dfa956" strokeWidth="1.5"/>
        </svg>;
    }
    if (failedSrc === src) {
        return <span className="item-art-fallback grid place-items-center text-[#92764a]" aria-hidden="true">
            {fallbackLabels[item.code] ?? '◇'}
        </span>;
    }
    return <img className={large ? 'hero' : undefined} alt="" src={src} onError={() => setFailedSrc(src)} />;
}
