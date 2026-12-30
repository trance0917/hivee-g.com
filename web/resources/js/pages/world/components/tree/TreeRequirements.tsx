import {rarities, type ItemRarity} from '../itemRarity';

export type TreeGoal = {
    level:number;
    target_exp:number;
    rows:{source:'harvest'|'boss'; rarity:ItemRarity; required:number; offered:number}[];
};

/** 同じグレードでも収穫物とボス素材は別に数える。種類を指定しないことも明示する。 */
export default function TreeRequirements({goal}:{goal:TreeGoal|null}) {
    if (!goal?.rows.length) return null;
    return <section className="tree-requirements" aria-label="次の奉納条件">
        <h3>Lv. {goal.level} への奉納条件</h3>
        <p>村のみんなで集めます。各枠のグレードが同じなら、品名は問いません。</p>
        <ul>{goal.rows.map(row=><li key={row.source+row.rarity}>
            <span>{row.source === 'harvest' ? '収穫物' : 'ボス素材'}　{rarities[row.rarity].label}</span>
            <strong>{row.offered.toLocaleString()} / {row.required.toLocaleString()}個</strong>
            <span>{row.offered >= row.required ? '達成' : 'あと'+(row.required-row.offered).toLocaleString()+'個'}</span>
        </li>)}</ul>
    </section>;
}
