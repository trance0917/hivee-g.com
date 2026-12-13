import {useState} from 'react';
import {fairyAppearance, SpecialtyEmblem} from '../panels/CharacterName';

export type PublicFairy = {id:number;name:string;level:number;specialty:1|2;equipment:Record<string,{code:string;name:string}>};
const arrowClass = 'grid size-7 shrink-0 place-items-center rounded border border-[#d8bd8c] bg-[#fffaf0] text-xl leading-none text-[#74542d] hover:bg-[#f2e6cd] active:bg-[#ead7b4] pointer-coarse:size-9';
const slots = [
    ['head','頭',33,9],['amulet','お守り',81,19],['body','服',51,28],['weapon','武器',18,45],
    ['arms','腕',82,48],['belt','ベルト',51,52],['feet','靴',49,81],
] as const;
export default function ResidentFairies({fairies}:{fairies:PublicFairy[]}) {
    const [index,setIndex]=useState(0);
    const [selected,setSelected]=useState('');
    const fairy=fairies[index];
    if (!fairy) return <section><h3>妖精</h3><p>まだいません。</p></section>;
    const {key:kind, grade} = fairyAppearance(fairy.specialty, fairy.level);
    function switchTo(delta:number){setSelected('');setIndex((index+delta+fairies.length)%fairies.length);}
    return <section><header className="flex items-center justify-between">
        <h3 className="flex items-center gap-1.5 font-semibold">
            妖精<SpecialtyEmblem specialty={fairy.specialty} level={fairy.level}/>
        </h3>
        {fairies.length>1 && <div className="flex items-center gap-2">
            <button type="button" className={arrowClass} aria-label="前の妖精" onClick={()=>switchTo(-1)}>‹</button>
            <span className="whitespace-nowrap tabular-nums">{index+1} / {fairies.length}</span>
            <button type="button" className={arrowClass} aria-label="次の妖精" onClick={()=>switchTo(1)}>›</button>
        </div>}</header>
        <div className="relative mx-auto mt-1 aspect-[44/76] max-w-[242px] overflow-hidden rounded border border-amber-300">
            <img className="size-full object-cover" alt={fairy.name} src={`/assets/images/characters/select-${kind}-${grade}.png`}/>
            {slots.map(([slot,label,x,y])=>{
                const item=fairy.equipment[slot];
                const name=label+' · '+(item?.name??'未装備');
                return <button key={slot} aria-label={name} title={name} onClick={()=>setSelected(name)} style={{
                    left:(kind==='hunter' && (slot==='weapon'||slot==='arms')?100-x:x)+'%',top:y+'%',
                }} className="absolute grid aspect-square w-[22%] -translate-1/2 place-items-center rounded border border-white/90 bg-white/50 p-1 text-[10px]">
                    {item?<img className="size-full object-contain" alt={item.name} src={'/assets/images/items/equipment/'+item.code+'.webp'}/>:label}
                </button>;
            })}
        </div><div className="mt-1 text-center text-xs">{fairy.name}　Lv. {fairy.level}</div><p role="status" className="text-center text-xs">{selected}</p>
    </section>;
}
