// 予告の詳細を開く前に開催情報が変わった場合も、APIの案内を表示する。
import axios from 'axios';
import {create} from 'zustand';

export const path = '/api/world/bosses';
export type Target = {id:number; ticket?:string};
export type Pin = Target & {name:string; hex:string; lat:number; lng:number; hp:number; max:number; preview:boolean; code:string};
// 全国一覧には詳細を開く署名を含めない。参加人数は移動中を含むユーザー数。
export type ActiveBoss = Omit<Pin, 'ticket'|'preview'> & {
    place:string; starts_at:number; ends_at:number; participants:number;
};
type Deployment = {character_id:number; event_id:number; returns_at:number|null; arrives_at:number};
export type BossJourney = Deployment & {
    name:string; target:string; sent_at:number; return_started_at:number|null; next_at:number|null;
    // 派遣確定時の地形速度を往復別に保持。以前の派遣には到着割合がない。
    // 途中撤退では通常の復路を使わず、往路上の折り返し位置から逆走する。
    route:{out:string[];back:string[];out_offsets?:number[];back_offsets?:number[];turn_from?:number;turn_offsets?:number[]};
};
export type Activity = BossJourney & {phase:'bossOutbound'|'bossWaiting'|'bossReturning'};

// 戦闘の集計と同じく到着時刻ちょうどを含む。途中で引き返した妖精は元の到着予定を過ぎても待機しない。
export function bossActivityAt(row:BossJourney, nowMs:number):Activity {
    const phase = row.returns_at !== null ? 'bossReturning' : row.arrives_at * 1000 <= nowMs ? 'bossWaiting' : 'bossOutbound';
    return {...row,phase};
}

// 同じ派遣を地図・妖精一覧・右下で共通表示する。到着しても攻撃は次の定刻まで待つ。
export function bossStatus(raid:Activity) {
    if(raid.phase==='bossReturning') return {label:'帰還中', gem:'amber', end:raid.returns_at! * 1000};
    if(raid.phase==='bossOutbound') return {label:'移動中', gem:'blue', end:raid.arrives_at * 1000};
    return {label:'現地待機', gem:'ruby', end:raid.next_at ? raid.next_at * 1000 : undefined};
}
type Board = {
    pins:Pin[]; selected:Target|null; active:Activity[];
    open:(target:Target|null)=>void;
};
// マップの表示範囲と選択中の出現を分離し、移動後も参加済みの部屋に戻れる。
export const useBossBoard=create<Board>(set=>({pins:[],selected:null,active:[],open:selected=>set({selected})}));

export const when=(at:number)=>new Date(at*1000).toLocaleString('ja-JP',{timeZone:'Asia/Tokyo',month:'numeric',day:'numeric',hour:'2-digit',minute:'2-digit'});
export const message=(e:unknown)=>axios.isAxiosError(e)?e.response?.data?.message??'通信に失敗しました。':'状況を更新してください。';
export type Supply={name:string;code:string;kind:'fruit'|'guard'|'dew'|'wing'|'heal';label:string;value:number;count:number};
// カテゴリ未記録の旧開催・獲得履歴はすべて other のボス専用素材。
export type Reward={name:string;code:string;category?:string;rarity:string;pool:number;character:number|null};
// 回復時刻はサーバー秒。満タンや回復停止中の妖精は予約しない。
// 駐屯地からの直線距離と装備込みの上限は収穫のみ。討伐は実際の経路の往路・復路の時間を受け取る。
export type Fairy={id:number;name:string;level:number;hp:number;max:number;next_recovery_at:number|null;type:number;weapon:number;armor:number;revision:number;seconds?:number;back?:number};
export type Party=Deployment & {id:number;hp:number;damage:number;xp:number;settled_at:number|null;reason:string|null;lost:boolean;revision:number;hit_limit:number;
    stats:{name:string;level:number;max:number;cap:number;hit:number;taken:number;buffs:Record<string,number>;items:number[]};
    last_round:{hits:number;damage:number;time:number;limit:number}|null};
// 表示する率は本人の初回派遣時（派遣前は現在）の村のボーナスを含む。
export type Rules={name:string;area:string;code:string;hp:number;counter:number;hunt:number;gather:number;exp:number;loot:Reward[];rates:number[][];terrain_bonus_percent:number};
export type Detail={now:number;count:number;damage:number;draws:number;rewards:Reward[]|null;party:Party[];fairies:Fairy[];items:Supply[];
    event:{id:number;rules:Rules;starts_at:number;ended_at:number|null;ends_at:number;next_at:number;period:number;hp:number}};
export type Act=(work:()=>Promise<unknown>)=>Promise<void>;
