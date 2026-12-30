import { useEffect, useId, useRef, useState } from 'react';
import { useCharacters, useUser } from '@/stores/useInitialDataStore';
import { useWorldMapController } from '../../context/WorldMapContext';
import type { DestinationMode } from '../../hooks/useFairyDestinations';
import { bossStatus, useBossBoard, type Activity } from '../bosses/state';
import { activeTripFor, expeditionActivity, type Trip } from '../expeditions/types';
import { HarvestBagPanel } from '../inventory/FairyDetailsModal';
import type { Fairy } from '../inventory/FairyList';
import { FairyActionIcon } from '../FairyActionButtons';
import PanelGuide from '../guides/PanelGuide';
import FairyAvatar from '../FairyAvatar';
// 地図と共有する選択を参照し、親パネルへの依存を避ける。
import type { FairyPanel } from '../../stores/useWorldUIStore';
import { SpecialtyEmblem } from './CharacterName';
import { travelDuration } from './travelDuration';
import './FairyDock.css';

export type FairyDockProps = {
    onPick: (id: number, mode: DestinationMode) => void;
    cancelPick: () => void;
    onTrip: (id: number) => void;
    trips: Trip[];
    onShop: () => void;
    fairyPanel: FairyPanel;
    onFairyPanel: (panel: FairyPanel) => void;
    onReturnHome: (id: number) => void;
    onShowFairy?: (id: number) => void;
    clockOffset?: number;
};

type Companion = Fairy & {
    slot: number;
    stay_village: { longitude: number; latitude: number } | null;
};
type Entry = {
    fairy: Companion;
    trip?: Trip;
    raid?: Activity;
};

// 合同遠征では同じ班でも移動・合流待ち・帰着の時刻が違う。銘板と残り時間は本人の状態に合わせる。
function activity({ fairy, trip, raid }: Entry) {
    if (raid) return bossStatus(raid);
    const member = trip?.members.find(row => row.mine && row.id === fairy.id);
    if (trip && member) {
        const { phase, deadline } = expeditionActivity(trip, member);
        const label = { waiting: '出発待ち', outbound: '移動中', rendezvous: '合流待ち', harvesting: '収穫中', returning: '帰還中', done: '帰着' }[phase];
        return { label, gem: phase === 'returning' ? 'amber' : 'blue', end: deadline ? Date.parse(deadline) : undefined };
    }
    if (fairy.arrives_at || fairy.destination_village_id) {
        return { label: '移動中', gem: 'blue', end: fairy.arrives_at ? Date.parse(fairy.arrives_at) : undefined };
    }
    return { label: '待機中', gem: 'green', end: undefined };
}

// 開いたカードだけで時刻を更新する。期限を過ぎてもサーバーが確定するまで待機中には戻さない。
function Remaining({ end, offset, prefix = '残り' }: { end: number; offset: number; prefix?: string }) {
    const [now, setNow] = useState(Date.now);
    useEffect(() => {
        const timer = window.setInterval(() => setNow(Date.now()), 1000);
        return () => window.clearInterval(timer);
    }, []);
    const seconds = Math.ceil((end - now - offset) / 1000);
    return <span>{seconds > 0 ? prefix + ' ' + travelDuration(seconds) : '状況を確認中'}</span>;
}

function FairyCard({ entry, actions }: { entry: Entry; actions: FairyDockProps }) {
    const { fairy, raid, trip } = entry;
    const { onFairyPanel, onPick, onTrip, onReturnHome, onShowFairy, clockOffset = 0 } = actions;
    const homeId = useUser()?.village_id;
    const { focusVillage, ready } = useWorldMapController();
    const stay = fairy.stay_village;
    const status = activity(entry);
    const moving = !!(fairy.arrives_at || fairy.destination_village || fairy.destination_village_id);
    const stationed = !!stay && !trip && !moving && !raid;
    const close = () => onFairyPanel(null);
    // 右側：妖精と精霊樹の成長は初期データを表示。HP・体力は仮置き。
    // 精霊樹は村情報へ移し、ここでは装備反映済みのバッグ重量と妖精の経験値を使う。
    const percent = fairy.exp_progress_percent.toFixed(2) + '%';
    return <div className="fairy-card">
        <header>
            <SpecialtyEmblem specialty={fairy.specialty} level={fairy.level} />
            <h2>{fairy.name}</h2>
            <span>Lv.{fairy.level}</span>
            {/* 行き先を選ぶ前に遠征と駐屯の違いを読める。 */}
            <PanelGuide topic="travel" related={['village', 'storage', 'results']}/>
            <button type="button" aria-label="妖精の操作を閉じる" onClick={close}>×</button>
        </header>
        <div className="fairy-xp">
            EXP
            <progress aria-label={fairy.name + 'の経験値'} aria-valuetext={percent} value={fairy.exp_progress_percent} max={100} />
            {percent}
        </div>
        <div className="fairy-load" data-full={fairy.bag_full}>
            <FairyActionIcon action="bag" className="size-5" />
            バッグ <strong>{fairy.bag_weight.toLocaleString('ja-JP')} / {fairy.bag_capacity.toLocaleString('ja-JP')}</strong>
            {fairy.bag_full && <span>満杯</span>}
        </div>
        {(raid || trip || moving) && <p className="fairy-journey">
            <span>{raid ? raid.name + '・' + status.label
                : trip ? trip.destination + '・' + status.label
                : (fairy.destination_village?.display_name ?? '目的地') + 'へ移動中'}</span>
            {status.end != null && Number.isFinite(status.end) && <Remaining end={status.end} offset={clockOffset}
                prefix={raid?.phase === 'bossWaiting' ? '次の戦闘まで' : raid?.phase === 'bossOutbound' ? '到着まで' : '残り'} />}
        </p>}
        <div className="fairy-controls">
            {/* 討伐中は出発村の操作の代わりに本人の討伐状況へ案内する。 */}
            {/* 到着後は現在地と戦闘開始までの時間を地図で確認する。 */}
            {(trip || raid) && onShowFairy ? <button type="button" disabled={!ready}
                onClick={() => { close(); onShowFairy(fairy.id); }}>{raid?.phase === 'bossWaiting' ? '現在地' : '経路'}</button>
                : !raid && stay && <button type="button" disabled={!ready}
                    onClick={() => { close(); focusVillage([stay.longitude, stay.latitude]); }}>
                    {moving || trip ? '出発地' : '現在地'}
                </button>}
            <button type="button" onClick={() => onFairyPanel({ kind: 'bag', fairyId: fairy.id })}>バッグ</button>
            {raid ? <button type="button" className="fairy-primary"
                onClick={() => { close(); useBossBoard.getState().open({ id: raid.event_id }); }}>討伐状況</button>
                : trip ? <button type="button" className="fairy-primary"
                    onClick={() => { close(); onTrip(trip.id); }}>遠征詳細</button>
                    : <button type="button" className="fairy-primary" disabled={!stationed || fairy.bag_full}
                        onClick={() => onPick(fairy.id, 'harvest')}>遠征</button>}
        </div>
        {/* 荷下ろしに向かえるよう、満杯時も駐屯地の変更は残す。 */}
        {stationed && <div className="fairy-relocation">
            <button type="button" onClick={() => onPick(fairy.id, 'station')}>駐屯地を移動</button>
            {homeId && fairy.village_id !== homeId && <button type="button" onClick={() => onReturnHome(fairy.id)}>所属村へ帰還</button>}
        </div>}
        {stationed && fairy.bag_full && <p className="text-xs">バッグがいっぱいです。荷下ろしすると採集に行けます。</p>}
    </div>;
}

export default function FairyDock(props: FairyDockProps) {
    const player = useUser();
    const transfer = player?.village_journey;
    const { trips, fairyPanel, onFairyPanel, cancelPick, onShop, onReturnHome } = props;
    const fairies: Companion[] = useCharacters();
    const deployments = useBossBoard(s => s.active);
    const panelId = useId();
    const row = useRef<HTMLDivElement>(null);
    const panel = useRef<HTMLDivElement>(null);
    const entries = fairies.map(fairy => ({
        fairy, trip: activeTripFor(trips, fairy.id), raid: deployments.find(r => r.character_id === fairy.id),
    }));
    const selected = transfer ? undefined : entries.find(entry => entry.fairy.id === fairyPanel?.fairyId);
    const selectedId = selected?.fairy.id;
    const many = entries.length > 3;

    useEffect(() => {
        if (!fairyPanel) return;
        // 初期データ更新で対象が消えた場合、スマホのチャットを隠したままにしない。
        if (selectedId === undefined) {
            onFairyPanel(null);
            return;
        }
        // マップや遠征詳細からバッグを開いたときも、該当する顔を見える位置に戻す。
        row.current?.querySelector('[aria-expanded="true"]')?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        panel.current?.focus({ preventScroll: true });
    }, [fairyPanel, selectedId, onFairyPanel]);

    function page(direction: number) {
        if (row.current) row.current.scrollBy({ left: direction * row.current.clientWidth });
    }
    // 全員が同行している間は個別の顔・操作を隠し、本人の経路を開く共通ボタンに替える。
    if (transfer) return <aside className="fairy-dock" aria-label="所属村の移籍">
        <button type="button" className="pointer-events-auto rounded-lg border border-amber-400 bg-amber-50/95 px-4 py-2 shadow-md"
            onClick={()=>props.onShowFairy?.(-1)}>
            <strong className="block max-w-48 truncate">{player.village?.display_name}へ移籍中</strong>
            <Remaining end={transfer.end*1000} offset={props.clockOffset ?? 0}/>　<span className="underline">経路</span>
        </button>
    </aside>;
    if (!entries.length) return null;

    return <aside className="fairy-dock" aria-label="妖精の操作">
        <div className="fairy-strip">
            {many && <button type="button" className="fairy-page" aria-label="前の妖精を表示" onClick={() => page(-1)}>‹</button>}
            <div className="fairy-faces" ref={row}>
                {entries.map(entry => {
                    const { fairy } = entry;
                    const { label, gem } = activity(entry);
                    const active = selected === entry;
                    // 同じ系統の初期画像が並ぶ場合だけ、所有枠の番号で見分けられるようにする。
                    const sameFace = !fairy.avatar_url && fairies.some(other =>
                        other.id !== fairy.id && !other.avatar_url && other.specialty === fairy.specialty);
                    const name = fairy.name + '・' + label + (fairy.bag_full ? '・バッグ満杯' : '');
                    return <button type="button" key={fairy.id} aria-label={name} title={name}
                        data-slot={fairy.slot}
                        sound-effect="click-1" aria-expanded={active} aria-controls={active ? panelId : undefined}
                        onClick={() => {
                            cancelPick();
                            onFairyPanel(active ? null : { kind: 'actions', fairyId: fairy.id });
                        }}>
                        <span className="fairy-portrait" aria-hidden="true">
                            <FairyAvatar fairy={fairy} className="size-full" />
                            {sameFace && <span className="fairy-slot">{fairy.slot}</span>}
                            {fairy.bag_full && <FairyActionIcon action="bag" className="fairy-full" />}
                        </span>
                        <span className="fairy-plaque" data-gem={gem}>{label}</span>
                    </button>;
                })}
            </div>
            {many && <button type="button" className="fairy-page" aria-label="次の妖精を表示" onClick={() => page(1)}>›</button>}
        </div>
        {selected && <div id={panelId} ref={panel} className="fairy-popover" tabIndex={-1}
            role="region" aria-label={selected.fairy.name + (fairyPanel?.kind === 'bag' ? 'の収穫バッグ' : 'の操作')}
            onKeyDown={event => {
                if (event.key === 'Escape') {
                    event.stopPropagation();
                    onFairyPanel(null);
                    // キーボードで閉じたとき、顔の列が再表示されてから元のボタンへ戻す。
                    requestAnimationFrame(() => row.current?.querySelector<HTMLButtonElement>(
                        '[data-slot="' + selected.fairy.slot + '"]')?.focus({ preventScroll: true }));
                }
            }}>
            {fairyPanel?.kind === 'bag'
                ? <HarvestBagPanel key={selected.fairy.id} fairy={selected.fairy} trip={selected.trip} expanded={false}
                    onReturnHome={onReturnHome} onClose={() => onFairyPanel(null)} onShop={() => { onFairyPanel(null); onShop(); }} />
                : <FairyCard entry={selected} actions={props} />}
        </div>}
    </aside>;
}
