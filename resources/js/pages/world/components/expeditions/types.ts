import type { ItemRarity } from '../itemRarity';

export type Supply = { item_id: number; name: string; code: string; rarity: ItemRarity; effect: string; value: number; quantity: number };
export type Stock = Omit<Supply, 'item_id' | 'quantity'> & { id: number; available: number };
export type Reward = { first_harvest?: boolean; mastery_bonus?: "personal"|"tree"|null; code: string; name: string; category: string; rarity: ItemRarity; quantity: number; village_bonus: boolean };
export type Member = { unloaded_at_return?: boolean|null; awaiting_host?: boolean; departed_at?: string|null; arrives_at?: string|null; returns_at?: string|null; settled_at?: string|null; route?: Trip["route"]; id: number; mine: boolean; host: boolean; owner: string; name: string; specialty: 1 | 2; level: number; supplies: Supply[]; rewards?: Reward[]; exp?: number };
type Leg = { path: string[]; steps: number; seconds: number };
export type Trip = { id: number; title: string | null; destination: string; origin: string; target: string; recruiting: boolean; can_cancel?: boolean; unread: boolean;
    mode: 'solo'|'group'; state: 'waiting'|'outbound'|'harvesting'|'returning'|'done'; next_at: string|null; departed_at: string|null; harvest_at: string|null;
    harvest_seconds: number; return_departure_at: string|null;
    return_at: string|null; route: {out: Leg; back: Leg}|null; members: Member[] };
export type Fairy = { id: number; name: string; level: number; specialty: 1 | 2; origin: string; steps: number; out: number; back: number };
type FairySummary = Pick<Fairy, 'id'|'name'|'level'|'specialty'>;
type BagLoad = { weight: number; capacity: number };
export type FairyChoice = FairySummary & { steps?: number; out?: number; bag?: BagLoad };
export type Options = {
    fairies: Fairy[];
    full_fairies: (Omit<Fairy, 'out'|'back'> & { bag: BagLoad })[];
    busy_fairies: FairySummary[];
    solo_preparation_seconds: number;
    harvest_seconds: number;
    inventory: Stock[];
    destination: string;
};
export type ExpeditionScreen = { kind: 'form'; hex: string; fairy?: number; join?: number; edit?: number } | { kind: 'board'; target?: string; tab?: 'active'|'results'; resultId?: number } | { kind: 'trip'; id: number; fairy?: number; fromTarget?: string };
export const phase = { waiting: '出発待ち', outbound: '収穫地へ移動中', harvesting: '収穫中', returning: '帰路', done: '帰着' };
export const nextPhaseLabel = { waiting: '出発まで', outbound: '到着まで', harvesting: '収穫完了まで', returning: '帰着まで', done: '' };
export function isMyActiveTrip(trip: Trip) {
    return trip.state !== 'done' && trip.members.some(member => member.mine && !member.settled_at);
}

export function activeTripFor(trips: Trip[], id: number) {
    return trips.find(t => t.state !== 'done' && t.members.some(m => m.mine && !m.settled_at && m.id === id));
}

/** 合同収穫では出発・到着・帰着の時刻が妖精ごとに異なる。 */
export function expeditionActivity(trip: Trip, member: Member) {
    if (member.awaiting_host) return {phase: 'rendezvous', deadline: trip.harvest_at} as const;
    if (trip.state === 'outbound' || (trip.state === 'waiting' && member.departed_at)) {
        return {phase: 'outbound', deadline: member.arrives_at ?? trip.harvest_at} as const;
    }
    if (trip.state === 'returning') return {phase: 'returning', deadline: member.returns_at ?? trip.return_at} as const;
    return {phase: trip.state, deadline: trip.next_at};
}
export function duration(seconds: number) {
    return seconds >= 60 ? Math.floor(seconds / 60) + '分' + (seconds % 60 ? seconds % 60 + '秒' : '') : seconds + '秒';
}
export function effects(items: Supply[]) {
    return { bells: items.filter(s => s.effect === 'additional_harvest_draws').reduce((n,s) => n + s.value * s.quantity, 0),
        nectar: 100 + items.filter(s => s.effect === 'expedition_exp_percent').map(s => s.value - 100)
            .sort((a,b) => b-a).reduce((total, bonus, index) => total + bonus / (index+1), 0) };
}
