import { Link } from 'react-router-dom';
import type { MouseEvent } from 'react';
import JournalIcon from '../expeditions/JournalIcon';
import {useWorldSocial} from '../social/worldSocial';
import FairyGlyph from '../FairyGlyph';

type TopPanelProps = {
    onLeaveClick: (e: MouseEvent<HTMLAnchorElement>) => void;
    onInventoryClick?: () => void;
    onFairiesClick?: () => void;
    onCollectionClick?: () => void;
    onJournalClick?: () => void;
    unreadCount: number;
    profileId?: number;
    onShopClick?: () => void;
    onSettingsClick?: () => void;
};

/** 左上：マップ操作＋各ウィンドウの表示切替。 */
export default function TopPanel({ onLeaveClick, onShopClick, onInventoryClick, onFairiesClick, onCollectionClick, onJournalClick, unreadCount, profileId, onSettingsClick }: TopPanelProps) {
    const {openProfile, openInbox, unread} = useWorldSocial();

    return (
        <>
            <ul className="flex items-center gap-1">
                <li>
                    <Link to="/" className="flex flex-col items-center" onClick={onLeaveClick}>
                        <img className="w-[36px]" src="/assets/images/menu/icon-home.png" alt="ホーム" />
                    </Link>
                </li>
                <li>
                    {profileId ? <button type="button" onClick={() => openProfile(profileId)} aria-label="自分の村民手帳" title="村民手帳" className="rounded hover:bg-white/10">
                        <img className="w-[36px]" src="/assets/images/menu/icon-user.png" alt="" />
                    </button> : <Link to="/" onClick={onLeaveClick} className="flex items-center">
                        <img className="w-[36px]" src="/assets/images/menu/icon-user.png" alt="ユーザー" />
                    </Link>}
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
                {onCollectionClick && <li><button type="button" sound-effect="click-1" onClick={onCollectionClick} aria-label="アイテム図鑑" title="アイテム図鑑"
                    className="flex items-center gap-1 rounded px-2 py-1.5 text-sm hover:bg-white/10">
                    <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinejoin="round" aria-hidden="true">
                        <path d="M12 6C9 4 5 4 2 5v14c4-1 7-1 10 1 3-2 6-2 10-1V5c-4-1-7-1-10 1v14M5 8l4 1m-4 3 4 1m6-4 4-1m-4 5 4-1"/></svg>
                    <span className="max-[520px]:hidden">図鑑</span></button></li>}
                {onJournalClick && <li><button type="button" sound-effect="click-1" onClick={onJournalClick}
                    aria-label={unreadCount ? '遠征手帳、未読'+unreadCount+'件' : '遠征手帳'} title="遠征手帳"
                    className="relative flex items-center gap-1 rounded border border-[#b39767] px-2 py-1.5 text-sm hover:bg-white/10">
                    <JournalIcon/><span className="max-[420px]:hidden">遠征手帳</span>
                    {unreadCount > 0 && <span aria-hidden="true" className="absolute -right-0.5 -top-0.5 size-2 rounded-full bg-[#e26352] ring-2 ring-[#55432f]"/>}
                </button></li>}
                {profileId && <li><button type="button" sound-effect="click-1" onClick={openInbox}
                    aria-label={unread ? '通知、未読'+unread+'件' : '通知'} title="通知"
                    className="relative flex items-center rounded px-2 py-1.5 hover:bg-white/10">
                    <svg aria-hidden="true" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round"><path d="M5 10a7 7 0 0 1 14 0c0 4 1 6 2 7H3c1-1 2-3 2-7ZM9.5 20a3 3 0 0 0 5 0"/></svg>
                    {unread > 0 && <span aria-hidden="true" className="absolute right-1 top-0 size-2 rounded-full bg-[#e26352] ring-2 ring-[#55432f]"/>}
                </button></li>}
                {onShopClick && <li><button type="button" sound-effect="click-1" onClick={onShopClick} aria-label="ショップ"
                    className="flex items-center gap-1 rounded border border-[#c9a45a] bg-[#71542d] px-2.5 py-1.5 text-sm hover:bg-[#846530]">
                    <svg aria-hidden="true" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinejoin="round">
                        <path d="M3 10 5 4h14l2 6v2a3 3 0 0 1-4.5 2.5 3 3 0 0 1-4.5 0 3 3 0 0 1-4.5 0A3 3 0 0 1 3 12zM5 15v6h14v-6M9 4l-1 6m7-6 1 6"/>
                    </svg><span className="max-[420px]:hidden">ショップ</span></button></li>}
                {onSettingsClick && <li><button type="button" sound-effect="click-1" onClick={onSettingsClick}
                    aria-label="設定" title="設定" className="flex size-8 items-center justify-center rounded hover:bg-white/10">
                    <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinejoin="round">
                        <path d="m9.5 4 .7-2h3.6l.7 2 1.8 1 2.2-.4 1.9 3.1-1.4 1.7v2.2l1.4 1.8-1.9 3.1-2.2-.4-1.8 1-.7 2h-3.6l-.7-2-1.8-1-2.2.4-1.9-3.1L5 11.6V9.4L3.6 7.7l1.9-3.1 2.2.4z" transform="translate(0 1.5)"/>
                        <circle cx="12" cy="12" r="3.2"/>
                    </svg></button></li>}
            </ul>
        </>
    );
}
