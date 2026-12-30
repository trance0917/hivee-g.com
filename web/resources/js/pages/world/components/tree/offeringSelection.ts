import type {ItemRarity} from '../itemRarity';
import type {TreeGoal} from './TreeRequirements';

export type OfferingItem = {
    item_id:number; code:string; category:string; name:string; rarity:ItemRarity;
    // 画像のディレクトリを表すcategoryと、奉納条件の分類を分ける。
    source:'harvest'|'boss';
    available:string; unit_exp:number; preferred:boolean; percent:100|120|150;
};
// 未所持の好みも一覧の上で案内できるよう、倉庫残数とは独立して受け取る。
type Preference = Pick<OfferingItem, 'item_id'|'code'|'category'|'name'|'rarity'> & {ends_at:string; percent:120|150};
export type OfferingStock = {
    // 土地の内訳は現在の村、累計と受領済みの段階は本人のもの。
    blessings:{
        lands:{code:string; name:string; cells:number; total:number; awarded:number[]}[];
        // 品目と無償コインは同じ段階に併記できる。
        rewards:{threshold:number; coins:number; items:{item_id:number; name:string; quantity:number}[]}[];
    };
    previous_transfer:string|null; enabled:boolean; remaining_exp:number; preferences:Preference[]; items:OfferingItem[];
    exp:number; next_milestone:number; goals:TreeGoal[];
};
// 必要数を解除・緩和した後は、次回奉納で成長が再判定されるまで条件欄を探させない。
export function growthHint(goal: TreeGoal | null) {
    return goal?.rows.some(row => row.offered < row.required)
        ? '奉納条件を確認してください。'
        : '次の奉納でレベルが上がります。';
}

export const MAX_TYPES = 50;
export const MAX_QUANTITY = 9999;

// 予約分を除いた残数はBIGINTのまま受け取り、1回の上限に収まる数量だけ数値に直す。
export function quantityLimit(item:OfferingItem) {
    const available = BigInt(item.available);
    return available > BigInt(MAX_QUANTITY) ? MAX_QUANTITY : Number(available);
}

type Material = Pick<OfferingItem,'source'|'rarity'>;
function sameGroup(a:Material, b:Material) {
    return a.source === b.source && a.rarity === b.rarity;
}

export function summarize(stock:OfferingStock|undefined, quantities:Record<number,string>) {
    // 条件のない節目を飛び越えて、先の節目のボス素材を受け付けない。
    const goal = stock?.goals.find(g=>g.level === stock.next_milestone);
    function needed(item:OfferingItem) {
        const row = goal?.rows.find(row=>sameGroup(row,item));
        return row ? Math.max(0,row.required-row.offered) : 0;
    }
    const items = stock?.items.filter(item=>item.source !== 'boss' || needed(item) > 0) ?? [];
    // 検索で隠れた行も含め、確認画面と送信する明細は同じ選択から作る。
    const rows = items.flatMap(item => {
        const input = quantities[item.item_id] ?? '';
        if (!input || input === '0') return [];
        const quantity = Number(input);
        const invalid = !/^\d+$/.test(input) || quantity < 1 || quantity > quantityLimit(item);
        return [{item, quantity, invalid}];
    });
    // 同じ条件に該当する複数品を合算。入力欄の上限には自分以外の選択分だけを反映する。
    const selected = (group:Material, exceptId?:number) => rows.reduce((sum, row)=>
        !row.invalid && row.item.item_id !== exceptId && sameGroup(group,row.item) ? sum + row.quantity : sum, 0);
    function limitFor(item:OfferingItem) {
        const limit = quantityLimit(item);
        if (item.source !== 'boss') return limit;
        return Math.min(limit,Math.max(0,needed(item)-selected(item,item.item_id)));
    }
    const valid = rows.length > 0 && rows.length <= MAX_TYPES &&
        rows.every(row => !row.invalid && row.quantity <= limitFor(row.item));
    const quantity = valid ? rows.reduce((sum, row) => sum + row.quantity, 0) : 0;
    const exp = valid ? rows.reduce((sum, row) => sum + row.quantity * row.item.unit_exp, 0) : 0;
    // 上限で減るのは精霊樹への加算だけ。功績には補正後の全額が残り、上限に達しても奉納できる。
    // 今回の品を加算できるのは直近の節目だけ。次の条件にも同じ品を数えない。
    const preview = goal && valid ? {...goal, rows:goal.rows.map(row=>({
        ...row, offered:row.offered + selected(row),
    }))} : goal;
    const blocked = stock?.goals.find(g=>(preview?.level === g.level ? preview : g).rows.some(row=>row.offered < row.required));
    const room = blocked ? Math.max(0,blocked.target_exp - (stock?.exp ?? 0)) : Infinity;
    const treeExp = Math.min(exp, stock?.remaining_exp ?? 0, room);
    const lines = valid ? rows.map(({item, quantity}) => ({
        item_id:item.item_id, quantity, unit_exp:item.unit_exp,
    })).sort((a,b) => a.item_id - b.item_id) : [];
    return {items, rows, valid, quantity, exp, treeExp, lines, preview, blocked, limitFor};
}

// 通信が途切れたときだけ同じ受付番号を再利用する。村に戻った場合も移籍前とは区別する。
export function offeringKey(owner:number, hex:string, transfer:string|null, lines:ReturnType<typeof summarize>['lines']) {
    return ['hivee:offering', owner, hex, transfer ?? 'first',
        ...lines.map(line => [line.item_id, line.quantity, line.unit_exp].join('-'))].join(':');
}
