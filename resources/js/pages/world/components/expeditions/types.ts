import type { ItemRarity } from '../itemRarity';

export type Supply = { item_id: number; name: string; code: string; rarity: ItemRarity; effect: string; value: number; quantity: number };
export type Stock = Omit<Supply, 'item_id' | 'quantity'> & { id: number; available: number };
// 発見済みの箱名だけを受け取る。現在地と候補は公開しない。
export type Reward = { treasure?: string; first_harvest?: boolean; mastery_bonus?: "personal"|"tree"|null; code: string; name: string; category: string; rarity: ItemRarity; quantity: number; village_bonus: boolean };
export type Member = { unloaded_at_return?: boolean|null; awaiting_host?: boolean; departed_at?: string|null; arrives_at?: string|null; returns_at?: string|null; settled_at?: string|null; route?: Trip["route"]; id: number; mine: boolean; host: boolean; owner: string; name: string; specialty: 1 | 2; level: number; supplies: Supply[]; rewards?: Reward[]; exp?: number };
// 所属村による短縮がある場合のみ、各マスに到着する時点を片道の時間に対する割合で受け取る。
type Leg = { path: string[]; steps: number; seconds: number; offsets?: number[] };
export type Trip = { id: number; title: string | null; destination: string; origin: string; target: string; recruiting: boolean; can_cancel?: boolean; unread: boolean;
    mode: 'solo'|'group'; state: 'waiting'|'outbound'|'harvesting'|'returning'|'done'; next_at: string|null; departed_at: string|null; harvest_at: string|null;
    harvest_seconds: number; return_departure_at: string|null;
    return_at: string|null; route: {out: Leg; back: Leg}|null; members: Member[] };
type FairySummary = { id: number; name: string; level: number; specialty: 1 | 2 };
type Candidate = FairySummary & { origin: string; steps: number };
// 所要時間と同じ編成で計算した、候補本人の効果・編成合計・通常抽選1回の百分率。
export type Fairy = Candidate & {
    out: number; back: number;
    specialty_bonus_percent: number;
    hunting_bonus_percent: number;
    gathering_bonus_percent: number;
    drop_rates: Record<ItemRarity, number>;
};
type BagLoad = { weight: number; capacity: number };
// 選べない理由が遠征中と区別できるよう、範囲外の妖精にも起点と距離を残す。
export type FairyChoice = FairySummary & { steps?: number; out?: number; bag?: BagLoad; specialty_bonus_percent?: number; distance?:number; range?:number };
export type Options = {
    fairies: Fairy[];
    full_fairies: (Candidate & { bag: BagLoad })[];
    out_of_range?: (Candidate & {distance:number; range:number})[];
    busy_fairies: FairySummary[];
    solo_preparation_seconds: number;
    harvest_seconds: number;
    inventory: Stock[];
    destination: string;
    terrain_name: string | null;
    terrain_bonus_percent: number;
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
