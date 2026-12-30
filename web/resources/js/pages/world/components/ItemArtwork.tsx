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

export function itemArtworkSrc(category: string, code: string) {
    // 妖怪の固有素材は旧アイテムとコードが共通なので、差し替えた絵だけ再取得する。
    // 地形収穫品も品目コードを引き継ぐ。村詳細・図鑑・倉庫で旧画像のキャッシュを使わない。
    const version = /^boss_(tomori|gonta|yuki|shio)_3$/.test(code) ? '?v=yokai1' : category === 'harvest' ? '?v=materials5' : '';
    return '/assets/images/items/' + encodeURIComponent(category) + '/' + encodeURIComponent(code) + '.webp' + version;
}

export default function ItemArtwork({ item, large = false }: Props) {
    const src = item.image ?? itemArtworkSrc(item.category, item.code);
    const [failedSrc, setFailedSrc] = useState('');
    // 奉納の祝福は地形ごとに色の違う、金の葉で包んだ雫。
    if (item.code.startsWith('blessing_')) {
        const hue = [...item.code].reduce((n,c)=>(n*31+c.charCodeAt(0))%360,0);
        return <svg viewBox="0 0 96 96" aria-hidden="true" className="size-full max-h-32">
            <path d="M48 5Q44 18 25 43C9 66 29 86 48 87C73 85 84 61 71 43Q52 18 48 5Z"
                fill={'hsl('+hue+' 65% 55%)'} stroke="#8e612a" strokeWidth="3"/>
            <path d="M48 11L30 48L48 78L66 48Z" fill="#fff" opacity=".35"/>
            <path d="M49 23L54 43L66 48L54 52L48 69L43 52L30 48L43 43Z" fill="#fffbea"/>
            <path d="M48 88Q9 83 6 48Q23 58 30 72L15 36Q28 37 36 70L48 88Q85 82 90 48Q74 57 66 72L81 36Q68 37 60 70Z"
                fill="#f9d683" stroke="#97662a" strokeWidth="2" strokeLinejoin="round"/>
            <path d="M48 73L57 83L48 93L39 83Z" stroke="#97662a" strokeWidth="2" fill="#fffae3"/>
        </svg>;
    }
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
