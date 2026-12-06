export type Supply = { item_id: number; name: string; code: string; effect: string; value: number; quantity: number };
export type Stock = Omit<Supply, 'item_id' | 'quantity'> & { id: number; available: number };
export type Reward = { code: string; name: string; category: string; rarity: 'normal'|'rare'|'super_rare'|'epic'; quantity: number; village_bonus: boolean };
export type Member = { id: number; mine: boolean; host: boolean; owner: string; name: string; specialty: number; level: number; supplies: Supply[]; rewards?: Reward[]; exp?: number };
type Leg = { path: string[]; steps: number; seconds: number };
export type Trip = { id: number; title: string | null; destination: string; origin: string; target: string; recruiting: boolean;
    mode: 'solo'|'group'; state: 'waiting'|'outbound'|'returning'|'done'; next_at: string|null; departed_at: string|null; harvest_at: string|null;
    return_at: string|null; route: {out: Leg; back: Leg}|null; members: Member[] };
export type Fairy = { id: number; name: string; level: number; specialty: number; origin: string; station: string; steps: number; out: number; back: number };
export type Options = { fairies: Fairy[]; inventory: Stock[]; destination: string };
export type ExpeditionScreen = { kind: 'form'; hex: string; fairy?: number; join?: number; edit?: number } | { kind: 'board'; origin?: string } | { kind: 'trip'; id: number };
export const phase = { waiting: '出発待ち', outbound: '収穫地へ移動中', returning: '帰路', done: '帰着' };
export function duration(seconds: number) {
    return seconds >= 60 ? Math.floor(seconds / 60) + '分' + (seconds % 60 ? seconds % 60 + '秒' : '') : seconds + '秒';
}
export function effects(items: Supply[]) {
    return { bells: items.filter(s => s.effect === 'additional_harvest_draws').reduce((n,s) => n + s.value * s.quantity, 0),
        nectar: items.find(s => s.effect === 'expedition_exp_percent')?.value ?? 100 };
}
