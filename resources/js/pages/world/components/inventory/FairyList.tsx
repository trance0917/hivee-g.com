import { useEffect, useState } from 'react';
import { activeTripFor, expeditionActivity, phase, type Trip } from '../expeditions/types';
import CharacterName from '../panels/CharacterName';
import { ExperienceBar } from '../panels/ExperienceGauge';
import { travelDuration } from '../panels/travelDuration';
import FairyAvatar from '../FairyAvatar';
import { bossStatus, useBossBoard, type Activity } from '../bosses/state';

export type Fairy = {
    id: number; name: string; specialty: 1 | 2; level: number; exp: number; exp_progress_percent: number;
    avatar_url?: string | null;
    village_id: number | null; destination_village_id: number | null;
    destination_village: {display_name: string} | null; arrives_at: string | null;
    bag_weight: number; bag_capacity: number; bag_full: boolean;
};

const clock = new Intl.DateTimeFormat('ja-JP', {hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23'});

export function statusFor(fairy: Fairy, trip?: Trip, raid?: Activity) {
    // 所属村にいるように見えても、本人の討伐派遣があればそちらを優先する。
    if (raid) {
        const {label, end} = bossStatus(raid);
        return {label: raid.name + '・' + label, deadline: end ? new Date(end).toISOString() : null, returning:raid.phase === 'bossReturning'};
    }
    const member = trip?.members.find(m => m.id === fairy.id);
    if (trip && member) {
        const activity = expeditionActivity(trip, member);
        const label = activity.phase === 'rendezvous' ? '合流待ち' : phase[activity.phase];
        return {label, deadline: activity.deadline, returning: activity.phase === 'returning'};
    }
    if (fairy.arrives_at) {
        return {label: (fairy.destination_village?.display_name ?? '駐屯地') + 'へ移動中', deadline: fairy.arrives_at};
    }
    return {label: '駐屯中', deadline: null};
}

export default function FairyList({fairies, trips, clockOffset, onSelect}: {
    fairies: Fairy[]; trips: Trip[]; clockOffset: number; onSelect: (id: number) => void;
}) {
    const [now, setNow] = useState(Date.now);
    const raids = useBossBoard(s => s.active);
    const rows = fairies.map(fairy => {
        const raid = raids.find(row => row.character_id === fairy.id);
        return {fairy, raid, status: statusFor(fairy, activeTripFor(trips, fairy.id), raid)};
    });
    const ticking = rows.some(({status}) => status.deadline);
    useEffect(() => {
        if (!ticking) return;
        setNow(Date.now());
        const timer = window.setInterval(() => setNow(Date.now()), 1000);
        return () => window.clearInterval(timer);
    }, [ticking]);

    return <ul className="grid grid-cols-1 gap-2 px-2 pb-3 sm:grid-cols-2 sm:px-3">
        {rows.map(({fairy, status, raid}) => {
            const end = Date.parse(status.deadline ?? '');
            const seconds = Math.max(0, Math.ceil((end - now - clockOffset) / 1000));
            return <li key={fairy.id} className="min-w-0">
                <button type="button" onClick={() => onSelect(fairy.id)}
                    className="flex h-full w-full flex-col justify-between gap-2 rounded-md border border-[#ddc49a] bg-[#fffaf0]/80 p-2.5 text-left text-sm hover:border-[#b18a51] hover:bg-[#f8edd6] focus-visible:outline-2 focus-visible:outline-amber-700">
                    <span className="flex w-full items-center gap-2">
                        {/* 顔を変更しても系統と段階の紋章を見分けられるよう、名前と並べて表示する。 */}
                        <span aria-hidden="true" className="shrink-0"><FairyAvatar fairy={fairy} className="size-10 border border-[#c5a16a]"/></span>
                        <CharacterName name={fairy.name} specialty={fairy.specialty} level={fairy.level} hideLevel />
                        <span className={'ml-auto shrink-0 text-xs tabular-nums ' + (fairy.bag_full ? 'font-semibold text-red-700' : 'text-stone-600')}>
                            重量 {fairy.bag_weight} / {fairy.bag_capacity}
                        </span>
                    </span>
                    <span className="grid w-full gap-1.5">
                        <ExperienceBar name={fairy.name} level={fairy.level} percent={fairy.exp_progress_percent} kind="character"/>
                        <span className="flex flex-wrap items-center justify-between gap-x-1 text-xs">
                            <span className={'break-all ' + (!status.deadline ? 'text-[#50714a]' : status.returning ? 'text-red-700' : 'text-sky-800')}>
                                {status.label}
                            </span>
                            {Number.isFinite(end) && <span className="ml-auto tabular-nums text-stone-600">
                                {status.returning && <time dateTime={status.deadline ?? undefined}>{clock.format(end)} 帰着 · </time>}
                                {raid?.phase === 'bossWaiting' ? '次の戦闘まで' : '残り'} {travelDuration(seconds)}
                            </span>}
                        </span>
                    </span>
                </button>
            </li>;
        })}
    </ul>;
}
