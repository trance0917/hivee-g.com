import {useEffect, useState} from 'react';
import { roomTab, type ChatTab, type Room } from './chatRoomState';
import {combatCountdown} from './chatHudMetrics';

// 公開のタブは1つ。全体と近く（通常）の宛先・表示設定はそれぞれの部屋に分ける。
const tabs = {all: 'すべて', village: '村', plaza: '交流', boss: '討伐', direct: '個人', public: '公開'};

// 色に頼らず村民専用と交流広場を区別できるよう、切替と表示設定で同じ印を使う。
const marks = {
    village: 'M12 3a5 5 0 0 0-5 5 4.5 4.5 0 0 0 1 9h8a4.5 4.5 0 0 0 1-9 5 5 0 0 0-5-5ZM12 13v8M8 21h8',
    plaza: 'M12 21v-6Q12 3 22 3q0 11-10 11ZM12 17Q2 17 2 8q9 0 10 9ZM6 21h12',
    boss: 'M3 3l5 1 11 12-3 3L4 8ZM14 21l7-7M18 18l3 3M14.5 6.5 16 5l5-2-1 5-3 3M8 14l-3 3 2 2 3-3M3 14l7 7M6 18l-3 3',
    direct: 'M3 5h18v14H3ZM3 6l9 7 9-7',
    public: 'M3 12a9 9 0 1 0 18 0 9 9 0 1 0-18 0ZM3 12h18M12 3q-8 9 0 18 8-9 0-18Z',
    filter: 'M3 6h18M6 12h12M10 18h4',
    next: 'M9 6l6 6-6 6',
    down: 'M6 9l6 6 6-6',
    up: 'M6 15l6-6 6 6',
    check: 'M4 12l5 5L20 6',
    pen: 'M4 16 17 3l4 4L8 20l-5 1ZM14 6l4 4M13 21h8',
};

function Mark({name}: {name: keyof typeof marks}) {
    return <svg aria-hidden="true" viewBox="0 0 24 24" width="17" height="17" fill="none"
        stroke="currentColor" strokeWidth="1.75" strokeLinecap="round" strokeLinejoin="round">
        <path d={marks[name]}/>
    </svg>;
}

export function RoomTabs({tab, onTab, directDot, onFilter, filtering, unreadTabs}: {
    tab: ChatTab; onTab: (tab: ChatTab) => void; directDot: boolean; onFilter: () => void; filtering: boolean;
    unreadTabs?: ReadonlySet<ChatTab>;
}) {
    return <>
        <div className="chat-filters" role="group" aria-label="チャットの種類">
            {/* 単一選択。狭い画面でも同じ順に並べ、個人宛と各部屋の未読を同じ赤丸で示す。 */}
            {(Object.keys(tabs) as ChatTab[]).map(key => <button key={key} type="button"
                aria-pressed={tab === key} onClick={() => onTab(key)}>
                {tabs[key]}
                {(key === 'direct' ? directDot : unreadTabs?.has(key)) && <span className="chat-direct-dot">
                    <span className="sr-only">新着あり</span>
                </span>}
            </button>)}
        </div>
        <button type="button" className="chat-tune" aria-expanded={filtering} onClick={onFilter}
            aria-label="「すべて」に表示する会話を選ぶ" title="「すべて」に表示する会話を選ぶ">
            <Mark name="filter"/>
        </button>
    </>;
}

// 秒表示の更新は今開いている討伐の見出しだけ。サーバーへ定期的に発言を問い合わせない。
function CombatClock({nextAt}: {nextAt:number}) {
    const [now, setNow] = useState(Date.now);
    useEffect(()=>{
        let timer:number | undefined;
        const update = () => {
            window.clearTimeout(timer);
            if (document.hidden) return;
            const time = Date.now();
            setNow(time);
            if (nextAt > time) timer = window.setTimeout(update, Math.min(1000, nextAt - time));
        };
        update();
        document.addEventListener('visibilitychange', update);
        return ()=>{
            window.clearTimeout(timer);
            document.removeEventListener('visibilitychange', update);
        };
    },[nextAt]);
    return <span role="timer" className="tabular-nums">{combatCountdown(nextAt, now)}</span>;
}

function Destination({room, header}: {room: Room; header?: boolean}) {
    const group = roomTab(room.kind);
    return <>
        <span className="chat-room-mark"><Mark name={group}/></span>
        <span className="chat-room-text">
            <strong>{!header && tabs[group] + ' · '}{room.name}</strong>
            <small>{header && room.kind === 'boss' && room.nextAt && !room.busy
                ? <>参加者限定 · <CombatClock key={room.key} nextAt={room.nextAt}/></>
                : room.scope}</small>
        </span>
    </>;
}

// 送り先が一つしかない時は、切り替えられるように見せない。
export function RoomHeader({room, onSwitch}: {room: Room; onSwitch?: () => void}) {
    return onSwitch
        ? <button type="button" className="chat-room-header" data-kind={room.kind} onClick={onSwitch}>
            <Destination room={room} header/><small>切替</small><Mark name="down"/>
        </button>
        : <div className="chat-room-header" data-kind={room.kind}><Destination room={room} header/></div>;
}

export function RoomList({rooms, activeKey, hiddenKeys, onSelect, onToggle, onClose, drafts}: {
    rooms: readonly Room[]; activeKey?: string; hiddenKeys: ReadonlySet<string>; drafts: Readonly<Record<string, string>>;
    onSelect: (room: Room) => void; onToggle?: (key: string) => void; onClose: () => void;
}) {
    const title = onToggle ? '「すべて」に表示する会話' : activeKey && rooms.length
        ? tabs[roomTab(rooms[0].kind)] + 'の切替' : '話す場所を選ぶ';
    return <>
        <div className="chat-room-subhead">
            <h3>{title}</h3>
            <button type="button" onClick={onClose} autoFocus>戻る</button>
        </div>
        <div className="chat-room-list" role="group" aria-label={title}>
            {/* 絞り込みは表示だけを変更し、非表示にした会話も送信先一覧から選べるようにする。 */}
            {rooms.map(room => onToggle
                ? <label className="chat-room-check" key={room.key} data-kind={room.kind}>
                    <Mark name={roomTab(room.kind)}/>
                    {/* 個人の表示対象は同名の相手も公開IDで見分けられるようにする。 */}
                    <span>{tabs[roomTab(room.kind)]} · {room.name}
                        {room.recipient?.text_id && <small>（@{room.recipient.text_id}）</small>}
                    </span>
                    {room.unread && <small className="chat-room-unread">未読</small>}
                    <input type="checkbox" checked={!hiddenKeys.has(room.key)} onChange={() => onToggle(room.key)}/>
                </label>
                : <button className="chat-room-option" key={room.key} type="button" data-kind={room.kind}
                    aria-current={room.key === activeKey} onClick={() => onSelect(room)}>
                    <Destination room={room}/>
                    {room.unread && <small className="chat-room-unread">未読</small>}
                    {drafts[room.key]?.trim() && <small>下書き</small>}
                    <Mark name={room.key === activeKey ? 'check' : 'next'}/>
                </button>)}
            {!rooms.length && <p className="py-4 text-center">選べる会話はありません。</p>}
        </div>
    </>;
}

// 混在するタイムラインには直接投稿させず、選んだ部屋で宛先を確認してから入力する。
export function ChooseRoom({onClick}: {onClick: () => void}) {
    return <button type="button" className="chat-choose-room" onClick={onClick}>
        <Mark name="pen"/>話す場所を選ぶ<Mark name="up"/>
    </button>;
}
