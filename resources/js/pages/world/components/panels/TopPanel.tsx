import { useId, useMemo, useRef, useSyncExternalStore, type MouseEventHandler, type ReactNode } from 'react';
import { Link } from 'react-router-dom';
import DismissibleDialog from '@/components/DismissibleDialog';
import { useUser } from '@/stores/useInitialDataStore';
import { useWorldMapController } from '../../context/WorldMapContext';
import { readSpiritTreeGrowth, treeAtLevel } from '../../map/spiritTreeGrowth';
import JournalIcon from '../expeditions/JournalIcon';
import WorldMapGuide from '../guides/WorldMapGuide';
import { useWorldSocial } from '../social/worldSocial';
import FairyGlyph from '../FairyGlyph';
import './TopPanel.css';

type TopPanelProps = {
    onHomeVillageClick?: () => void;
    onLocalHarvest?: () => void;
    onInventoryClick?: () => void;
    onFairiesClick?: () => void;
    onCollectionClick?: () => void;
    onJournalClick?: () => void;
    onBossListClick?: () => void;
    hasActiveTrips: boolean;
    warehouseOverCapacity: boolean;
    unreadCount: number;
    profileId?: number;
    onShopClick?: () => void;
    onSettingsClick?: () => void;
    onLeaveClick: (path: string) => MouseEventHandler<HTMLAnchorElement>;
};

// 同じガイドや操作ボタンを二重に置かず、横幅に応じて表示場所を切り替える。
const wideScreen = window.matchMedia('(min-width: 48rem)');
function subscribeWidth(update: () => void) {
    wideScreen.addEventListener('change', update);
    return () => wideScreen.removeEventListener('change', update);
}

function Icon({ children }: { children: ReactNode }) {
    return <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor"
        strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round">{children}</svg>;
}

function Signals({ progress, alert }: { progress?: boolean; alert: boolean }) {
    if (!progress && !alert) return null;
    return <span aria-hidden="true" className="world-top-signals">
        {progress && <i />}{alert && <i className="world-top-alert" />}
    </span>;
}

function MenuButton({ label, title = label, icon, onClick, unread = 0, inProgress = false, warning = false }: {
    label: string;
    title?: string;
    icon: ReactNode;
    onClick: () => void;
    unread?: number;
    inProgress?: boolean;
    warning?: boolean;
}) {
    // 倉庫の超過は未読件数に含めず、赤い印だけを共用する。
    return <li>
        <button type="button" sound-effect="click-1" onClick={onClick}
            title={title} aria-label={unread > 0 ? `${title}、未読${unread}件` : title}>
            {icon}<span>{label}</span>
            <Signals progress={inProgress} alert={warning || unread > 0} />
        </button>
    </li>;
}

function HomeVillage({ onOpen }: { onOpen: () => void }) {
    const village = useUser()?.village;
    const { ready, resetView } = useWorldMapController();
    const level = village?.level;
    // 村詳細と同じ成長段階の画像を使う。村名は視点を維持し、照準だけで地図を戻す。
    const tree = useMemo(() => treeAtLevel(readSpiritTreeGrowth(), level), [level]);
    if (!village) return null;
    // 入村直後の再取得中も現在の村へ戻れるよう、経験値の補足は値が届いた時だけ付ける。
    const exp = village.exp_progress_percent;
    const label = `所属村 ${village.display_name}、精霊樹 Lv.${level}` + (typeof exp === 'number' ? `、経験値 ${exp.toFixed(2)}%` : '');
    return <div className="world-top-village">
        <button type="button" sound-effect="click-1" onClick={onOpen} aria-label={label} title={label}>
            {tree?.modelStage && <img width="34" height="34" src={`/assets/images/trees/stage-${tree.modelStage}.webp`} alt="" />}
            <strong>{village.display_name}</strong><span>Lv.{level}</span>
        </button>
        <button type="button" sound-effect="click-1" title="所属村へ視点を戻す" aria-label="所属村へ視点を戻す"
            disabled={!ready} onClick={resetView}>
            <Icon><circle cx="12" cy="12" r="8"/><path d="M12 1v5m0 12v5M1 12h5m12 0h5"/><circle cx="12" cy="12" r="1.6"/></Icon>
        </button>
    </div>;
}

export default function TopPanel({ onHomeVillageClick, onLocalHarvest, onShopClick, onInventoryClick, onFairiesClick,
    onCollectionClick, onJournalClick, onBossListClick, hasActiveTrips, warehouseOverCapacity, unreadCount, profileId,
    onSettingsClick, onLeaveClick }: TopPanelProps) {
    const { openProfile, openInbox, unread } = useWorldSocial();
    const menu = useRef<HTMLDialogElement>(null);
    const menuId = useId();
    const wide = useSyncExternalStore(subscribeWidth, () => wideScreen.matches);

    // 別ウィンドウを開く前にメニューを閉じ、フォーカスを次の操作先へ渡す。
    const choose = (action: () => void) => () => {
        menu.current?.close();
        action();
    };
    const shortcuts = <>
        {onInventoryClick && <MenuButton label="持ち物" onClick={choose(onInventoryClick)} warning={warehouseOverCapacity}
            title={warehouseOverCapacity ? '持ち物、倉庫の上限を超えています' : '持ち物'}
            icon={<Icon><path d="M8 7V5a4 4 0 0 1 8 0v2M5 7h14l2 13H3L5 7zM4 12h16M10 12v3h4v-3" /></Icon>}/>}
        {onJournalClick && <MenuButton label="遠征手帳" title={hasActiveTrips ? '遠征手帳、進行中の遠征あり' : '遠征手帳'}
            onClick={choose(onJournalClick)} icon={<JournalIcon/>} inProgress={hasActiveTrips} unread={unreadCount}/>}
        {/* 地図の表示範囲に関係なく、全国の出現中のボスを遠征手帳の隣から探せる。 */}
        {onBossListClick && <MenuButton label="ボス一覧" onClick={choose(onBossListClick)}
            icon={<Icon><path d="M3 3l4 1 12 13-2 2L4 7 3 3Zm12 17 5-5m-2 3 3 3M14 7l3-3 4-1-1 4-3 3M10 14l-5 5-2 2m1-6 5 5" /></Icon>}/>}
    </>;
    const guide = <div className="world-top-guide"><WorldMapGuide /></div>;
    // 右上に折り畳んだ機能の印も残す。通知ベルの件数は村民手帳の通知のみ。
    const progress = !wide && !!onJournalClick && hasActiveTrips;
    const alert = !wide && ((!!onInventoryClick && warehouseOverCapacity) || (!!onJournalClick && unreadCount > 0));
    const menuLabel = 'メニュー' + (progress ? '、遠征中' : '') + (alert ? '、確認事項あり' : '');

    return <nav className="world-top" aria-label="ワールドメニュー">
        {onHomeVillageClick && <HomeVillage onOpen={onHomeVillageClick} />}
        {(onLocalHarvest || onShopClick || (wide && (onInventoryClick || onJournalClick || onBossListClick))) &&
            <ul className="world-top-actions">
                {/* 現地収穫は妖精を選ばずに開く。スマホでも最初に見える位置に置く。 */}
                {onLocalHarvest && <MenuButton label="現地収穫" onClick={onLocalHarvest} icon={<Icon>
                    <path d="M20 10c0 5-8 12-8 12s-8-7-8-12a8 8 0 1 1 16 0Z"/>
                    <path d="M8 14c2-4 4-4 7-7M9 12c-1-4 2-5 7-6 0 5-2 8-7 6Z"/>
                </Icon>}/>}
                {/* ショップは画面幅にかかわらず、現地収穫の隣から直接開く。 */}
                {onShopClick && <MenuButton label="ショップ" onClick={onShopClick} icon={<Icon>
                    <path d="M3 10l2-6h14l2 6a3 3 0 0 1-6 0 3 3 0 0 1-6 0 3 3 0 0 1-6 0ZM9 10l1-6m5 6-1-6"/>
                    <path d="M5 13v8h14v-8M10 21v-5h4v5"/>
                </Icon>}/>}
                {wide && shortcuts}
            </ul>}
        <div className="world-top-tools">
            {profileId && <button type="button" sound-effect="click-1" onClick={openInbox} title="通知"
                aria-label={unread > 0 ? `通知、未読${unread}件` : '通知'}>
                <Icon><path d="M5 10a7 7 0 0 1 14 0c0 4 1 6 2 7H3c1-1 2-3 2-7ZM9.5 20a3 3 0 0 0 5 0"/></Icon>
                <Signals alert={unread > 0} />
            </button>}
            {wide && guide}
            <button type="button" sound-effect="click-1" aria-controls={menuId} aria-haspopup="dialog"
                aria-label={menuLabel} title={menuLabel} onClick={() => menu.current?.showModal()}>
                <Icon><path d="M4 6h16M4 12h16M4 18h16"/></Icon>
                <Signals progress={progress} alert={alert} />
            </button>
        </div>

        {/* モーダルで背面のマス誤選択を防ぎ、背景タップやEscで閉じても地図の位置を保つ。 */}
        <DismissibleDialog id={menuId} ref={menu} aria-label="ワールドメニュー" className="world-top-menu"
            onKeyDown={event => { if (event.key === 'Escape') event.stopPropagation(); }}>
            <header>メニュー<button type="button" sound-effect="click-1" aria-label="メニューを閉じる"
                onClick={() => menu.current?.close()}><Icon><path d="m6 6 12 12M6 18 18 6"/></Icon></button></header>
            <ul>
                {!wide && shortcuts}
                {profileId && <MenuButton label="村民手帳" title="自分の村民手帳" onClick={choose(() => openProfile(profileId))}
                    icon={<Icon><rect x="4" y="3" width="16" height="18" rx="2"/><circle cx="12" cy="9" r="2.5"/><path d="M8 16a4 4 0 0 1 8 0M2.5 7H5m-2.5 5H5m-2.5 5H5"/></Icon>}/>}
                {onFairiesClick && <MenuButton label="妖精" title="妖精の詳細" onClick={choose(onFairiesClick)} icon={<Icon><FairyGlyph/></Icon>}/>}
                {onCollectionClick && <MenuButton label="図鑑" title="アイテム図鑑" onClick={choose(onCollectionClick)} icon={<Icon><path d="M12 6C9 4 5 4 2 5v14c4-1 7-1 10 1 3-2 6-2 10-1V5c-4-1-7-1-10 1v14M5 8l4 1m-4 3 4 1m6-4 4-1m-4 5 4-1"/></Icon>}/>}
                {onSettingsClick && <MenuButton label="設定" onClick={choose(onSettingsClick)} icon={<Icon>
                    <path d="m9.5 4 .7-2h3.6l.7 2 1.8 1 2.2-.4 1.9 3.1-1.4 1.7v2.2l1.4 1.8-1.9 3.1-2.2-.4-1.8 1-.7 2h-3.6l-.7-2-1.8-1-2.2.4-1.9-3.1L5 11.6V9.4L3.6 7.7l1.9-3.1 2.2.4z" transform="translate(0 1.5)"/>
                    <circle cx="12" cy="12" r="3.2"/>
                </Icon>}/>}
                {!wide && <li>{guide}</li>}
                <li><Link to="/" onClick={event => { menu.current?.close(); onLeaveClick('/')(event); }}>
                    <Icon><path d="m3 10 9-7 9 7M5 9v12h5v-7h4v7h5V9"/></Icon>トップページへ
                </Link></li>
            </ul>
        </DismissibleDialog>
    </nav>;
}
