import {useEffect, useLayoutEffect, useRef, useState, type ReactNode} from 'react';
import SocialDialog from '../social/SocialDialog';
import {CHAT_MESSAGE_LIMIT} from './chatComposer';
import type {ChatKind} from './chatMessages';

export type ChatHudProps = {
    mode: 'mini' | 'open' | 'hidden';
    onModeChange: (next: ChatHudProps['mode']) => void;
};

// 縮小欄には時刻を除いた最新の発言と見出しだけを渡し、受信行の既読判定から切り離す。
// ボス出現は縮小欄にも表示するが、送信先や未読件数には加えない。
type Preview = {kind: ChatKind | 'boss'; isSentDirect: boolean; label: string; partner: string; body: string};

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
    // 吹き出しなら直前の表示フィルターで復帰。発言を押した時だけその種類に絞る。
    const showPreview = mode === 'mini' && preview;
    return <section className="world-chat chat-mini" aria-label="チャット" data-mode={showPreview ? 'mini' : 'hidden'}>
        <button type="button" className="chat-bubble" title="チャットを開く" onClick={() => onModeChange('open')}
            aria-label={`チャットを開く${unread ? '、個人チャット未読' + unread + '件' : ''}`}>
            <SpeechIcon/>
            {unread > 0 && <span className="chat-count">{unread > 99 ? '99+' : unread}</span>}
        </button>
        {showPreview && <>
            {/* 種類は色で表し、読み上げとツールチップには宛先や通常の範囲を残す。 */}
            <button type="button" className="chat-snippet" onClick={onPreview} title={preview.label + 'のチャットを開く'}
                data-kind={preview.kind} data-sent={preview.isSentDirect}>
                <span className="chat-snippet-heading">
                    <span className="sr-only">{preview.label} </span><strong>{preview.partner}</strong>
                </span>
                <span className="chat-snippet-text">{preview.body}</span>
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
                <p>入力欄の左で村・個人・全体・通常から送り先を選び、{CHAT_MESSAGE_LIMIT}文字以内で入力します。上のタブで読む会話を切り替えても、送り先は変わりません。</p>
                {/* 履歴の表示範囲と新着の目印を、送り先の説明と一緒に案内する。 */}
                <p>タブを切り替えると、その種類の最新50件を読み込みます。「個人」の赤い丸は、届いた個人チャットの目印です。</p>
            </section>
            <section>
                <h3 className="font-semibold text-amber-950">通常で近くの人と話す</h3>
                <p>「通常」を選んで位置情報を許可すると、現在地から半径5マス以内で参加中の人に届きます。その場で届いた会話は移動後も読めます。</p>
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

export function ChatWindow({onModeChange, onRestore, onHelp, filters, children}: Pick<ChatHudProps, 'onModeChange'> & {
    filters: ReactNode; children: ReactNode; onRestore: () => void; onHelp: () => void;
}) {
    const windowRef = useRef<HTMLElement>(null);
    // 高さだけ変えて、履歴・下書き・入力フォーカスを同じ窓に保つ。
    const [expanded, setExpanded] = useState(false);
    const resizeLabel = expanded ? 'チャットを通常の高さに戻す' : 'チャットを大きく開く';
    // 「戻す」とEscapeでは、窓が縮んだ後の高さに合わせて最新の発言に復帰する。
    useLayoutEffect(() => {
        if (!expanded) onRestore();
    }, [expanded, onRestore]);

    useEffect(() => {
        const viewport = window.visualViewport;
        if (!viewport) return;
        // iOS等でソフトキーボードが地図に被っても、実際に見える領域に送信欄を置く。
        const adjust = () => {
            const style = windowRef.current?.style;
            const clipped = Math.max(0, window.innerHeight - viewport.height - viewport.offsetTop);
            style?.setProperty('--chat-keyboard', clipped + 'px');
            style?.setProperty('--chat-view-height', viewport.height + 'px');
        };
        adjust();
        viewport.addEventListener('resize', adjust);
        viewport.addEventListener('scroll', adjust);
        return () => {
            viewport.removeEventListener('resize', adjust);
            viewport.removeEventListener('scroll', adjust);
        };
    }, []);

    return <section ref={windowRef} className="world-chat chat-open" aria-label="チャット" data-expanded={expanded}
        onKeyDown={e => {
            if (e.key !== 'Escape' || e.nativeEvent.isComposing) return;
            if (expanded) setExpanded(false);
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
