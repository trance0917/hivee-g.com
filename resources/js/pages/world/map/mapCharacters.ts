import { isValidCell } from 'h3-js';
import type { Trip } from '../components/expeditions/types';

export const activityLabels = {
    waiting: '出発待ち', outbound: '到着まで', harvesting: '収穫完了まで',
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
    const active = new Map<number, Trip>();
    for (const trip of expeditions) {
        if (trip.state === 'done') continue;
        for (const member of trip.members) if (member.mine) active.set(member.id, trip);
    }
    const result: MapCharacter[] = [];
    for (const fairy of fairies) {
        const home = fairy.stay_village?.hex_id;
        if (!home || !isValidCell(home)) continue;
        const model: MapCharacter = { id: fairy.id, name: fairy.name, specialty: fairy.specialty, hexId: home, activity: null, trip: null };
        const trip = active.get(fairy.id);
        if (trip && trip.state !== 'done') {
            const returning = trip.state === 'returning';
            if ((returning || trip.state === 'harvesting') && isValidCell(trip.target)) model.hexId = trip.target;
            const until = Date.parse(trip.next_at ?? '');
            if (Number.isFinite(until)) model.activity = { phase: trip.state, until };
            if (trip.route && (returning || trip.state === 'outbound')) {
                model.trip = returning ? track(trip.route.back.path, trip.return_departure_at, trip.return_at)
                    : track(trip.route.out.path, trip.departed_at, trip.harvest_at);
            }
        } else if (fairy.destination_village && fairy.travel_path?.[0] === home && fairy.travel_path.at(-1) === fairy.destination_village.hex_id) {
            model.trip = track(fairy.travel_path, fairy.departed_at, fairy.arrives_at);
            if (model.trip) model.activity = { phase: 'relocating', until: model.trip.end };
        }
        result.push(model);
    }
    return result;
}
