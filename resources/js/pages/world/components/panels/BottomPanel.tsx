import { useCallback, useEffect, useState, useSyncExternalStore } from 'react';
import { useExperienceSync } from '../../hooks/useExperienceSync';
import { useWorldUIStore } from '../../stores/useWorldUIStore';
import { OPEN_DIRECT_CHAT } from '../social/browserNotices';
import { OPEN_BOSS_CHAT } from './chatRoomState';
import ChatPanel from './ChatPanel';
import type { ChatHudProps } from './ChatHud';
import FairyDock, { type FairyDockProps } from './FairyDock';
import HexInfoPanel from './HexInfoPanel';
import './WorldHud.css';

// チャットの試作画面とワールド画面で同じ表示状態を使う。
type ChatMode = ChatHudProps['mode'];
const compactQuery = '(max-width: 767px), (max-height: 500px)';

function watchSize(onChange: () => void) {
    const screen = window.matchMedia(compactQuery);
    screen.addEventListener('change', onChange);
    return () => screen.removeEventListener('change', onChange);
}

function isCompact() {
    return window.matchMedia(compactQuery).matches;
}

/**
 * ワールド画面下部のUI。チャット75% + キャラクター情報25% だった共通枠を廃止し、
 * 左右の幅を圧迫しないよう操作は枠の右下にまとめ、閉じた後も開くボタンを残す。
 * 右側：妖精と精霊樹の成長は初期データを表示。HP・体力は仮置きだったため今回の表示には含めない。
 */
export default function BottomPanel(props: FairyDockProps) {
    // 画面サイズや表示内容を切り替えても経験値と再接続の購読は一つだけ維持する。
    useExperienceSync();
    const compact = useSyncExternalStore(watchSize, isCompact, () => false);
    const villageOpen = useWorldUIStore(state => state.windows.hexInfo);
    // PCは会話と入力欄を常設する。幅を切り替えても、スマホの自動縮小でPC側の選択を変えない。
    const [desktopChat, setDesktopChat] = useState<ChatMode>('open');
    const [mobileChat, setMobileChat] = useState<ChatMode>('mini');
    const chat = compact ? mobileChat : desktopChat;
    const changeChat = useCallback((next: ChatMode) => {
        // スマホの妖精操作は直近の一枚を優先。村詳細だけは通知からチャットを開いても背面に残す。
        if (compact && next === 'open') useWorldUIStore.getState().setFairyPanel(null);
        if (compact) setMobileChat(next);
        else setDesktopChat(next);
    }, [compact]);

    useEffect(() => {
        const showChat = () => changeChat('open');
        window.addEventListener(OPEN_DIRECT_CHAT, showChat);
        // 討伐詳細からも同じチャットを開き、スマホの妖精操作を手前に残さない。
        window.addEventListener(OPEN_BOSS_CHAT, showChat);
        return () => {
            window.removeEventListener(OPEN_DIRECT_CHAT, showChat);
            window.removeEventListener(OPEN_BOSS_CHAT, showChat);
        };
    }, [changeChat]);

    // 表示と高さを別々に持ち、拡大中に閉じても同じ高さで開き直せるようにする。
    // 拡大中のチャットが移動先を覆わないように、通常の高さへ戻す。
    const coverChat = compact && !!props.fairyPanel;
    useEffect(() => {
        if (coverChat) setMobileChat(current => current === 'open' ? 'mini' : current);
    }, [coverChat]);

    useEffect(() => {
        if (!compact || chat !== 'open') return;
        // 村民手帳や妖精の操作では閉じない。地図を直接触ったら、スマホの窓だけ縮小する。
        const collapse = (event: PointerEvent) => {
            if (event.target instanceof Element && event.target.closest('.world-screen .maplibregl-canvas')) setMobileChat('mini');
        };
        document.addEventListener('pointerdown', collapse, true);
        return () => document.removeEventListener('pointerdown', collapse, true);
    }, [compact, chat]);

    return (
        <>
            {/* 旧仕様では村情報はチャットの上に表示し、下部パネルを閉じたら一緒に隠す。今は村の選択だけに連動。 */}
            <HexInfoPanel trips={props.trips} onOpenFairy={fairyId => {
                // 顔を押したときと同じく行き先選択を解除し、村の窓を右下の操作カードに切り替える。
                props.cancelPick();
                props.onFairyPanel({ kind: 'actions', fairyId });
            }} />
            {/* 左側：チャット。フレームごと隠してもChatPanelはマウントしたままなので、受信・下書き・フィルターを維持する。 */}
            <div hidden={coverChat}>
                <ChatPanel trips={props.trips} mode={coverChat ? 'hidden' : chat} onModeChange={changeChat} />
            </div>
            {/* 右側：討伐中は出発村の操作の代わりに本人の討伐状況へ案内する。荷下ろしに向かえるよう、満杯時も駐屯地の変更は残す。 */}
            {(!compact || (!villageOpen && chat !== 'open')) && <FairyDock {...props} />}
        </>
    );
}
