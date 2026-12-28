import {useLayoutEffect, useRef, useState, type ReactNode} from 'react';
import SocialDialog from '../social/SocialDialog';
import {CHAT_MESSAGE_LIMIT} from './chatComposer';
import type {ChatKind} from './chatMessages';
import {chatViewport} from './chatHudMetrics';

export type ChatHudProps = {
    mode: 'mini' | 'open' | 'hidden';
    onModeChange: (next: ChatHudProps['mode']) => void;
};

// 縮小欄には時刻を除いた最新の発言と見出しだけを渡し、受信行の既読判定から切り離す。
// ボス出現は縮小欄にも表示するが、送信先や未読件数には加えない。
type Preview = {kind: ChatKind; isSentDirect: boolean; label: string; partner: string; body: string};

function SpeechIcon() {
    return <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.4" strokeLinejoin="round">
        <path d="M3 4h18v13H10l-5 4v-4H3Z"/>
        <path d="M8 10.5h.01M12 10.5h.01M16 10.5h.01" strokeWidth="2" strokeLinecap="round"/>
    </svg>;
}

// 手帳の画像を使えない発言は、妖精の顔で代用せず名前の頭文字で区別する。
export function ChatPortrait({name, url}: {name: string; url?: string | null}) {
    const [failed, setFailed] = useState<string>();
    return <span className="chat-portrait" aria-hidden="true">
        {url && failed !== url ? <img src={url} loading="lazy" alt="" onError={() => setFailed(url)}/> : Array.from(name)[0]}
    </span>;
}

export function ChatLauncher({mode, onModeChange, preview, unread, onPreview}: ChatHudProps & {
    preview?: Preview; unread: number; onPreview: () => void;
}) {
    // 吹き出しなら直前の表示フィルターで復帰。発言を押した時だけその部屋を開く。
    const showPreview = mode === 'mini' && preview;
    return <section className="world-chat chat-mini" aria-label="チャット" data-mode={showPreview ? 'mini' : 'hidden'}>
        <button type="button" className="chat-bubble" title="チャットを開く" onClick={() => onModeChange('open')}
            aria-label={`チャットを開く${unread ? '、個人チャット未読' + unread + '件' : ''}`}>
            <SpeechIcon/>
            {unread > 0 && <span className="chat-count">{unread > 99 ? '99+' : unread}</span>}
        </button>
        {showPreview && <>
            {/* 種類は色と部屋名で表し、読み上げとツールチップにも残す。個人宛の本文は伏せる。 */}
            <button type="button" className="chat-snippet" onClick={onPreview} title={preview.label + 'のチャットを開く'}
                data-kind={preview.kind} data-sent={preview.isSentDirect}>
                <span className="chat-snippet-heading">
                    <strong>{preview.label}</strong><span>{preview.partner}</span>
                </span>
                <span className="chat-snippet-text">{preview.kind === 'direct' ? '個人メッセージを見る' : preview.body}</span>
            </button>
            <button type="button" className="chat-fold" title="アイコンだけ表示" aria-label="アイコンだけ表示"
                onClick={() => onModeChange('hidden')}>−</button>
        </>}
    </section>;
}

// 会話のスクロール位置と下書きを保ち、Escではこの案内だけを閉じる。
export function ChatHelp({close}: {close: () => void}) {
    return <SocialDialog title="チャットの使い方" compact close={close}>
        <div className="space-y-3 leading-relaxed">
            <section>
                <h3 className="font-semibold text-amber-950">メッセージを送る</h3>
                <p>「すべて」では発言の部屋名か「話す場所を選ぶ」を押します。開いた部屋が送り先です。入力欄の上の送信先を確かめ、{CHAT_MESSAGE_LIMIT}文字以内で送ります。下書きは部屋ごとに残ります。</p>
                {/* 履歴の表示範囲と新着の目印を、送り先の説明と一緒に案内する。 */}
                <p className="mt-1">「すべて」に表示する会話は、上の絞り込みボタンで選べます。最初は「公開」の会話を除いて表示します。「村」「交流」「討伐」「個人」の赤い丸は、未読の目印です。</p>
            </section>
            <section>
                <h3 className="font-semibold text-amber-950">村・交流・討伐で話す</h3>
                <p>「村」は所属村の村民専用です。「交流」では所属村と、自分の妖精が駐屯している村の交流広場に参加できます。発言はあなたのユーザー名で表示されます。</p>
                {/* メンションも村民全員に届くことを、個人宛の操作と分けて説明する。 */}
                <p className="mt-1">村で「@ 宛先」か発言横の「@」を押すと、村人を1人指定できます。宛名と本文は村民全員に見えます。</p>
                <p className="mt-1">「討伐」は同じ討伐の参加者だけの会話です。次の戦闘までの時間を部屋名の下で確認できます。複数の広場や討伐に参加しているときは、部屋名の横の「切替」から移れます。</p>
            </section>
            <section>
                <h3 className="font-semibold text-amber-950">リアクションを付ける</h3>
                <p>発言の笑顔のボタンから絵文字を1つ選びます。別の絵文字で付け替え、同じ絵文字をもう一度押すと取り消せます。</p>
            </section>
            <section>
                <h3 className="font-semibold text-amber-950">公開で話す</h3>
                <p>「全体」はワールドの全員に公開されます。「近く（通常）」を選んで位置情報を許可すると、現在地から半径5マス以内で参加中の人に届きます。その場で届いた会話は移動後も読めます。</p>
                <p className="mt-1">現在地はマス単位で更新し、相手には表示しません。「GPSを停止」で参加をやめられます。</p>
            </section>
            <section>
                <h3 className="font-semibold text-amber-950">個人チャットで返信する</h3>
                <p>発言の右端にある返信アイコンを押すと、その相手にだけ送れます。自分が送った発言はオレンジ、届いた発言は濃いピンクです。</p>
            </section>
            <section>
                <h3 className="font-semibold text-amber-950">ミュート・通報する</h3>
                <p>相手の名前を押し、村民手帳の「…」から選びます。ミュートは設定の「ミュート一覧」からも解除できます。</p>
            </section>
        </div>
    </SocialDialog>;
}

export function ChatWindow({onModeChange, onRestore, onHelp, onDismissSheet, filters, children}: Pick<ChatHudProps, 'onModeChange'> & {
    filters: ReactNode; children: ReactNode; onRestore: () => void; onHelp: () => void;
    onDismissSheet?: () => void;
}) {
    const windowRef = useRef<HTMLElement>(null);
    // 高さだけ変えて、履歴・下書き・入力フォーカスを同じ窓に保つ。
    const [expanded, setExpanded] = useState(false);
    const resizeLabel = expanded ? 'チャットを通常の高さに戻す' : 'チャットを大きく開く';
    // 「戻す」とEscapeでは、窓が縮んだ後の高さに合わせて最新の発言に復帰する。
    useLayoutEffect(() => {
        if (!expanded) onRestore();
    }, [expanded, onRestore]);

    useLayoutEffect(() => {
        const viewport = window.visualViewport;
        const panel = windowRef.current;
        if (!panel) return;
        const parent = panel.offsetParent;
        // iOS等でソフトキーボードが地図に被っても、実際に見える領域に送信欄を置く。
        const adjust = () => {
            const bounds = chatViewport(parent?.getBoundingClientRect().bottom ?? window.innerHeight,
                viewport?.offsetTop ?? 0, viewport?.height ?? window.innerHeight);
            panel.style.setProperty('--chat-keyboard', bounds.inset + 'px');
            panel.style.setProperty('--chat-view-height', bounds.height + 'px');
        };
        adjust();
        // 可視領域の移動と、地図の高さ自体が変わるブラウザの両方を追う。
        const observer = new ResizeObserver(adjust);
        if (parent) observer.observe(parent);
        window.addEventListener('resize', adjust);
        viewport?.addEventListener('resize', adjust);
        viewport?.addEventListener('scroll', adjust);
        return () => {
            observer.disconnect();
            window.removeEventListener('resize', adjust);
            viewport?.removeEventListener('resize', adjust);
            viewport?.removeEventListener('scroll', adjust);
        };
    }, []);

    return <section ref={windowRef} className="world-chat chat-open" aria-label="チャット" data-expanded={expanded}
        onKeyDown={e => {
            if (e.key !== 'Escape' || e.nativeEvent.isComposing) return;
            // 切替や絞り込みの表示中は会話へ戻す。高さ・縮小状態は次のEscapeで変更する。
            if (onDismissSheet) onDismissSheet();
            else if (expanded) setExpanded(false);
            else onModeChange('mini');
        }}>
        <header>
            <SpeechIcon/><h2>チャット</h2>
            {filters}
            <button type="button" className="chat-help-button" aria-label="チャットの使い方" title="チャットの使い方"
                aria-haspopup="dialog" onClick={onHelp}>
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round">
                    <circle cx="12" cy="12" r="10"/>
                    <path d="M9 9a3 3 0 1 1 4.6 2.5c-1.2.8-1.6 1.3-1.6 2.5M12 17h.01"/>
                </svg>
            </button>
            <button type="button" className="chat-resize" aria-expanded={expanded} aria-label={resizeLabel}
                title={resizeLabel} onClick={() => setExpanded(value => !value)}>
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
                    <path d="m5 12 7-7 7 7M5 19l7-7 7 7"/>
                </svg>
                {expanded ? '戻す' : '開く'}
            </button>
            <button type="button" aria-label="チャットを縮小" title="チャットを縮小" onClick={() => onModeChange('mini')}>−</button>
            <button type="button" aria-label="アイコンだけ表示" title="アイコンだけ表示" onClick={() => onModeChange('hidden')}>×</button>
        </header>
        {children}
    </section>;
}
