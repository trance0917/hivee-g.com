import { isValidCell } from 'h3-js';
import type { Activity } from '../components/bosses/state';
// 地図の状態判定はViteを経由しないNodeの回帰テストでも同じ実装を読む。
import { expeditionActivity, type Trip, type Member } from '../components/expeditions/types.ts';

export const activityLabels = {
    transferring: '移籍先まで',
    waiting: '出発待ち', rendezvous: '収穫開始まで', outbound: '到着まで', harvesting: '収穫完了まで',
    returning: '帰着まで', relocating: '駐屯地への到着まで',
    bossOutbound: '討伐地まで', bossWaiting: '現地到着・次の戦闘まで', bossReturning: '駐屯地へ帰着まで',
};
export type MapCharacter = {
    id: number; name: string; hexId: string; specialty: number;
    activity: { phase: keyof typeof activityLabels; until: number } | null;
    trip: { path: string[]; start: number; end: number; reverseFrom?: number; offsets?: number[] } | null;
    boss?: {target: string; name: string; index: number; count: number};
};
type Fairy = { id: number; name: string; specialty: number; stay_village?: { hex_id: string } | null;
    destination_village?: { hex_id: string } | null; travel_path?: string[] | null;
    departed_at?: string | null; arrives_at?: string | null; travel_offsets?: number[] };

function track(path?: string[] | null, from?: string | null, to?: string | null, offsets?: number[]): MapCharacter['trip'] {
    const start = Date.parse(from ?? ''), end = Date.parse(to ?? '');
    return path && path.length > 1 && path.every(isValidCell) && end > start ? { path, start, end, ...(offsets && {offsets}) } : null;
}

function applyBossJourney(model: MapCharacter, raid: Activity, deployments: Activity[]) {
    const home = model.hexId;
    const party = deployments.filter(row => row.event_id === raid.event_id);
    model.boss = {target:raid.target, name:raid.name, index:party.indexOf(raid), count:party.length};
    const returning = raid.phase === 'bossReturning';
    const waiting = raid.phase === 'bossWaiting';
    const turn = raid.return_started_at ?? raid.arrives_at;
    const interrupted = returning && turn < raid.arrives_at;
    const end = (returning ? raid.returns_at! : waiting ? raid.next_at ?? raid.arrives_at : raid.arrives_at) * 1000;
    model.activity = {phase:raid.phase, until:end};
    if ((waiting || (returning && !interrupted)) && isValidCell(raid.target)) model.hexId = raid.target;
    if (waiting) return;

    // 到着前に討伐・撤退したときは、往路上で歩いた区間だけを現在地点から逆にたどる。
    const start = (returning ? turn : raid.sent_at) * 1000;
    const path = returning && !interrupted ? raid.route.back : raid.route.out;
    if (path.length && path.every(isValidCell) && end > start) {
        // 同一マス内の派遣でも駐屯位置からボスの前まで歩く。
        model.trip = {path:path.length === 1 ? [path[0], path[0]] : path, start, end};
        // 討伐の途中帰還では折り返した位置までの往路の時間配分を逆に使う。
        const offsets = interrupted ? raid.route.turn_offsets ?? raid.route.out_offsets
            : returning ? raid.route.back_offsets : raid.route.out_offsets;
        if (offsets) model.trip.offsets = offsets;
        if (interrupted) model.trip.reverseFrom = raid.route.turn_from ?? (turn - raid.sent_at) / (raid.arrives_at - raid.sent_at);
    } else if (returning) {
        model.hexId = home;
    }
}

export type VillageJourney = {path: string[]; start: number; end: number; offsets?: number[] | null};

export function mapCharacters(fairies: Fairy[], expeditions: Trip[], deployments: Activity[] = [],
    journey?: VillageJourney | null, playerName = 'あなた'): MapCharacter[] {
    // 移籍中は全妖精を隠し、同じ線上を歩く本人だけを描画・タップの対象にする。
    if (journey && journey.path.length >= 2 && journey.path.every(isValidCell)) {
        const start = journey.start * 1000, end = journey.end * 1000;
        return [{ id: -1, name: playerName, specialty: 0, hexId: journey.path[0],
            activity: { phase: 'transferring', until: end },
            trip: { path: journey.path, start, end, ...(journey.offsets && { offsets: journey.offsets }) } }];
    }
    const active = new Map<number, {trip: Trip; member: Member}>();
    for (const trip of expeditions) {
        if (trip.state === 'done') continue;
        for (const member of trip.members) if (member.mine && !member.settled_at) active.set(member.id, {trip, member});
    }
    const result: MapCharacter[] = [];
    for (const fairy of fairies) {
        const home = fairy.stay_village?.hex_id;
        if (!home || !isValidCell(home)) continue;
        const model: MapCharacter = { id: fairy.id, name: fairy.name, specialty: fairy.specialty, hexId: home, activity: null, trip: null };
        const raid = deployments.find(row => row.character_id === fairy.id);
        if (raid) {
            applyBossJourney(model, raid, deployments);
            result.push(model);
            continue;
        }
        const entry = active.get(fairy.id);
        if (entry && entry.trip.state !== 'done') {
            const {trip, member} = entry;
            const route = member.route ?? trip.route;
            const {phase, deadline} = expeditionActivity(trip, member);
            if (['rendezvous', 'returning', 'harvesting'].includes(phase) && isValidCell(trip.target)) {
                model.hexId = trip.target;
            }
            if (phase === 'outbound') {
                model.trip = track(route?.out.path, member.departed_at ?? trip.departed_at, deadline, route?.out.offsets);
            } else if (phase === 'returning') {
                model.trip = track(route?.back.path, trip.return_departure_at, deadline, route?.back.offsets);
            }
            const until = Date.parse(deadline ?? '');
            if (Number.isFinite(until) && phase !== 'done') model.activity = {phase, until};
        } else if (fairy.destination_village && fairy.travel_path?.[0] === home && fairy.travel_path.at(-1) === fairy.destination_village.hex_id) {
            model.trip = track(fairy.travel_path, fairy.departed_at, fairy.arrives_at, fairy.travel_offsets);
            if (model.trip) model.activity = { phase: 'relocating', until: model.trip.end };
        }
        result.push(model);
    }
    return result;
}
