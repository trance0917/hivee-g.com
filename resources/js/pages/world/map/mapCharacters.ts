import { isValidCell } from 'h3-js';
import type { Trip, Member } from '../components/expeditions/types';

export const activityLabels = {
    waiting: '出発待ち', rendezvous: '収穫開始まで', outbound: '到着まで', harvesting: '収穫完了まで',
    returning: '帰着まで', relocating: '駐屯地への到着まで',
};
export type MapCharacter = {
    id: number; name: string; hexId: string; specialty: number;
    activity: { phase: keyof typeof activityLabels; until: number } | null;
    trip: { path: string[]; start: number; end: number } | null;
};
type Fairy = { id: number; name: string; specialty: number; stay_village?: { hex_id: string } | null;
    destination_village?: { hex_id: string } | null; travel_path?: string[] | null;
    departed_at?: string | null; arrives_at?: string | null };

function track(path?: string[] | null, from?: string | null, to?: string | null): MapCharacter['trip'] {
    const start = Date.parse(from ?? ''), end = Date.parse(to ?? '');
    return path && path.length > 1 && path.every(isValidCell) && end > start ? { path, start, end } : null;
}

export function mapCharacters(fairies: Fairy[], expeditions: Trip[]): MapCharacter[] {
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
        const entry = active.get(fairy.id);
        if (entry && entry.trip.state !== 'done') {
            const {trip, member} = entry;
            const route = member.route ?? trip.route;
            const phase = member.awaiting_host ? 'rendezvous'
                : trip.state === 'waiting' && member.departed_at ? 'outbound' : trip.state;
            if (['rendezvous', 'returning', 'harvesting'].includes(phase) && isValidCell(trip.target)) {
                model.hexId = trip.target;
            }
            let deadline = trip.next_at;
            if (phase === 'outbound') {
                deadline = member.arrives_at ?? trip.harvest_at;
                model.trip = track(route?.out.path, member.departed_at ?? trip.departed_at, deadline);
            } else if (phase === 'returning') {
                deadline = member.returns_at ?? trip.return_at;
                model.trip = track(route?.back.path, trip.return_departure_at, deadline);
            } else if (phase === 'rendezvous') {
                deadline = trip.harvest_at;
            }
            const until = Date.parse(deadline ?? '');
            if (Number.isFinite(until) && phase !== 'done') model.activity = {phase, until};
        } else if (fairy.destination_village && fairy.travel_path?.[0] === home && fairy.travel_path.at(-1) === fairy.destination_village.hex_id) {
            model.trip = track(fairy.travel_path, fairy.departed_at, fairy.arrives_at);
            if (model.trip) model.activity = { phase: 'relocating', until: model.trip.end };
        }
        result.push(model);
    }
    return result;
}
