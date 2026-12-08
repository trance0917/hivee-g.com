import type { ReactNode } from 'react';
import JournalIcon from '../expeditions/JournalIcon';
import { useWorldSocial } from '../social/worldSocial';
import FairyGlyph from '../FairyGlyph';

type TopPanelProps = {
    onInventoryClick?: () => void;
    onFairiesClick?: () => void;
    onCollectionClick?: () => void;
    onJournalClick?: () => void;
    unreadCount: number;
    profileId?: number;
    onShopClick?: () => void;
    onSettingsClick?: () => void;
};

function MenuButton({ label, title = label, icon, onClick, unread = 0 }: {
    label: string;
    title?: string;
    icon: ReactNode;
    onClick: () => void;
    unread?: number;
}) {
    return <li>
        <button type="button" sound-effect="click-1" onClick={onClick}
            title={title} aria-label={unread > 0 ? `${title}、未読${unread}件` : title}
            className="relative flex min-h-8 items-center gap-1 whitespace-nowrap rounded px-2 py-1.5 text-[13px] leading-5 hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-amber-200 [&_svg]:size-[18px] [&_svg]:shrink-0">
            {icon}<span>{label}</span>
            {unread > 0 && <span aria-hidden="true" className="absolute right-0.5 top-0.5 size-2 rounded-full bg-[#e26352] ring-1 ring-[#55432f]"/>}
        </button>
    </li>;
}

function Icon({ children }: { children: ReactNode }) {
    return <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor"
        strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round">{children}</svg>;
}

export default function TopPanel({ onShopClick, onInventoryClick, onFairiesClick, onCollectionClick, onJournalClick, unreadCount, profileId, onSettingsClick }: TopPanelProps) {
    const { openProfile, openInbox, unread } = useWorldSocial();

    return <ul aria-label="ワールドメニュー" className="flex w-max items-center gap-1">
        {profileId && <MenuButton label="村民手帳" title="自分の村民手帳" onClick={() => openProfile(profileId)}
            icon={<Icon><rect x="4" y="3" width="16" height="18" rx="2"/><circle cx="12" cy="9" r="2.5"/><path d="M8 16a4 4 0 0 1 8 0M2.5 7H5m-2.5 5H5m-2.5 5H5"/></Icon>}/>}
        {onFairiesClick && <MenuButton label="妖精" title="妖精の詳細" onClick={onFairiesClick} icon={<Icon><FairyGlyph/></Icon>}/>}
        {onInventoryClick && <MenuButton label="インベントリ" onClick={onInventoryClick} icon={<Icon><path d="M8 7V5a4 4 0 0 1 8 0v2M5 7h14l2 13H3L5 7zM4 12h16M10 12v3h4v-3" /></Icon>}/>}
        {onCollectionClick && <MenuButton label="図鑑" title="アイテム図鑑" onClick={onCollectionClick} icon={<Icon><path d="M12 6C9 4 5 4 2 5v14c4-1 7-1 10 1 3-2 6-2 10-1V5c-4-1-7-1-10 1v14M5 8l4 1m-4 3 4 1m6-4 4-1m-4 5 4-1"/></Icon>}/>}
        {onJournalClick && <MenuButton label="遠征手帳" onClick={onJournalClick} icon={<JournalIcon/>} unread={unreadCount}/>}
        {profileId && <MenuButton label="通知" onClick={openInbox} icon={<Icon><path d="M5 10a7 7 0 0 1 14 0c0 4 1 6 2 7H3c1-1 2-3 2-7ZM9.5 20a3 3 0 0 0 5 0"/></Icon>} unread={unread}/>}
        {onShopClick && <MenuButton label="ショップ" onClick={onShopClick} icon={<Icon><path d="M3 10 5 4h14l2 6v2a3 3 0 0 1-4.5 2.5 3 3 0 0 1-4.5 0 3 3 0 0 1-4.5 0A3 3 0 0 1 3 12zM5 15v6h14v-6M9 4l-1 6m7-6 1 6"/></Icon>}/>}
        {onSettingsClick && <MenuButton label="設定" onClick={onSettingsClick} icon={<Icon>
            <path d="m9.5 4 .7-2h3.6l.7 2 1.8 1 2.2-.4 1.9 3.1-1.4 1.7v2.2l1.4 1.8-1.9 3.1-2.2-.4-1.8 1-.7 2h-3.6l-.7-2-1.8-1-2.2.4-1.9-3.1L5 11.6V9.4L3.6 7.7l1.9-3.1 2.2.4z" transform="translate(0 1.5)"/>
            <circle cx="12" cy="12" r="3.2"/>
        </Icon>}/>}
    </ul>;
}
