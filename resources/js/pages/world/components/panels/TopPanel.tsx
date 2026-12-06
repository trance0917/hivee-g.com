import { Link } from 'react-router-dom';
import type { MouseEvent } from 'react';
import JournalIcon from '../expeditions/JournalIcon';
import FairyGlyph from '../FairyGlyph';

type TopPanelProps = {
    onLeaveClick: (e: MouseEvent<HTMLAnchorElement>) => void;
    onInventoryClick?: () => void;
    onFairiesClick?: () => void;
    onJournalClick?: () => void;
    unreadCount: number;
    onShopClick?: () => void;
};

/** 左上：マップ操作＋各ウィンドウの表示切替。 */
export default function TopPanel({ onLeaveClick, onShopClick, onInventoryClick, onFairiesClick, onJournalClick, unreadCount }: TopPanelProps) {

    return (
        <>
            <ul className="flex items-center gap-1">
                <li>
                    <Link to="/" className="flex flex-col items-center" onClick={onLeaveClick}>
                        <img className="w-[36px]" src="/assets/images/menu/icon-home.png" alt="ホーム" />
                    </Link>
                </li>
                <li>
                    <Link to="/" className="flex flex-col items-center" onClick={onLeaveClick}>
                        <img className="w-[36px]" src="/assets/images/menu/icon-user.png" alt="ユーザー" />
                    </Link>
                </li>
                {onFairiesClick && <li><button type="button" sound-effect="click-1" onClick={onFairiesClick} aria-label="妖精の詳細" title="妖精の詳細"
                    className="flex items-center gap-1 rounded px-2 py-1.5 text-sm hover:bg-white/10">
                    <svg aria-hidden="true" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round"><FairyGlyph /></svg>
                    <span className="max-[520px]:hidden">妖精</span></button></li>}
                {onInventoryClick && <li><button type="button" sound-effect="click-1" onClick={onInventoryClick} aria-label="インベントリ"
                    className="flex items-center gap-1 rounded px-2 py-1.5 text-sm hover:bg-white/10">
                    <svg aria-hidden="true" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinejoin="round">
                        <path d="M8 7V5a4 4 0 0 1 8 0v2M5 7h14l2 13H3L5 7zM4 12h16M10 12v3h4v-3" />
                    </svg><span className="max-[420px]:hidden">インベントリ</span></button></li>}
                {onJournalClick && <li><button type="button" sound-effect="click-1" onClick={onJournalClick}
                    aria-label={unreadCount ? '遠征手帳、未読'+unreadCount+'件' : '遠征手帳'} title="遠征手帳"
                    className="relative flex items-center gap-1 rounded border border-[#b39767] px-2 py-1.5 text-sm hover:bg-white/10">
                    <JournalIcon/><span className="max-[420px]:hidden">遠征手帳</span>
                    {unreadCount > 0 && <span aria-hidden="true" className="absolute -right-0.5 -top-0.5 size-2 rounded-full bg-[#e26352] ring-2 ring-[#55432f]"/>}
                </button></li>}
                {onShopClick && <li><button type="button" sound-effect="click-1" onClick={onShopClick} aria-label="ショップ"
                    className="flex items-center gap-1 rounded border border-[#c9a45a] bg-[#71542d] px-2.5 py-1.5 text-sm hover:bg-[#846530]">
                    <svg aria-hidden="true" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinejoin="round">
                        <path d="M3 10 5 4h14l2 6v2a3 3 0 0 1-4.5 2.5 3 3 0 0 1-4.5 0 3 3 0 0 1-4.5 0A3 3 0 0 1 3 12zM5 15v6h14v-6M9 4l-1 6m7-6 1 6"/>
                    </svg><span className="max-[420px]:hidden">ショップ</span></button></li>}
            </ul>
        </>
    );
}
