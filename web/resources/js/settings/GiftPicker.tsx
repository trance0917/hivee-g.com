import {useState} from 'react';
import ItemArtwork from '../pages/world/components/ItemArtwork';
import {rarities, type ItemRarity} from '../pages/world/components/itemRarity';
import {giftSearch} from './giftSearch';

export type GiftItem = {
    id:number; code:string; name:string; kind:string; category:string; rarity:ItemRarity;
    image?:string; price:number|null; effects:string[]; description:string|null;
};
export type Line = {item_id:number; quantity:number};
export type Contents = {title:string; message:string; items:Line[]; coins:number};

const pageSize = 6;

// 一覧は数値を見比べやすい長さにして、対象と併用条件は詳細に残す。
function effectLabel(i:GiftItem) {
    if (i.code==='basket_eagle') return 'バッグの中身を回収';
    return i.effects[0]?.replace('遠征に参加する全員の','').replace('獲得経験値が通常の','獲得EXPが') || i.kind;
}

// 販売価格は参考情報。数量と無償コインの枚数だけを配布内容に含める。
type Rewards = Pick<Contents,'items'|'coins'>;
export function GiftContents({items, value, edit, remove, empty='プレゼントはまだ追加されていません。'}: {
    items:GiftItem[]; value:Rewards; edit?:(i:GiftItem)=>void; remove?:(id:number)=>void; empty?:string;
}) {
    return <div className="gift-bag" aria-live="polite">
        {!!value.coins && <strong>無償コイン {value.coins.toLocaleString()}枚</strong>}
        {value.items.map(line=>{
            const i = items.find(item=>item.id===line.item_id);
            if (!i) return <span key={line.item_id}>品目なし</span>;
            const content = <><ItemArtwork item={i}/>{i.name} <b>×{line.quantity}</b></>;
            return <div key={i.id}>
                {edit ? <button type="button" onClick={()=>edit(i)} aria-label={i.name+'の個数を編集'}>{content}</button> : content}
                {remove && <button type="button" onClick={()=>remove(i.id)} aria-label={i.name+'を外す'}>×</button>}
            </div>;
        })}
        {!value.items.length && !value.coins && <small>{empty}</small>}
    </div>;
}

export function GiftPicker({items,value,change,blessing=false}:{
    items:GiftItem[]; value:Rewards; change:(patch:Partial<Rewards>)=>void; blessing?:boolean;
}) {
    const [shop,setShop] = useState(items.some(i=>i.price!==null));
    const [query,setQuery] = useState('');
    const [category,setCategory] = useState('');
    const [grade,setGrade] = useState('');
    const [page,setPage] = useState(0);
    const [selected,select] = useState<number>();
    const [amount,quantity] = useState<number>();
    const categories = new Map(items.filter(i=>!shop || i.price!==null).map(i=>[i.category,i.kind]));
    const matches = giftSearch(query);
    const results = items.filter(i=>(!shop || i.price!==null) && (!category || category===i.category) &&
        (!grade || grade===i.rarity) && matches([i.name,i.kind,i.description,i.code,rarities[i.rarity].label,effectLabel(i),...i.effects]));
    const visible = results.slice(page*pageSize,(page+1)*pageSize);
    const item = visible.find(i=>i.id===selected) ?? visible[0];
    const current = (id:number) => value.items.find(i=>i.item_id===id)?.quantity;
    const count = amount ?? (item && current(item.id)) ?? 1;
    const valid = Number.isInteger(count) && count>=1 && count<=999;

    function firstPage() {
        setPage(0);select(undefined);quantity(undefined);
    }
    function reset(onlyShop:boolean, text='') {
        setShop(onlyShop);setQuery(text);setCategory('');setGrade('');firstPage();
    }
    function edit(i:GiftItem) {
        const onlyShop = i.price!==null;
        reset(onlyShop);
        setPage(Math.floor(items.filter(row=>!onlyShop || row.price!==null).indexOf(i)/pageSize));
        select(i.id);
        document.getElementById('gift-count')?.focus();
    }
    function put() {
        // 同じ品を追加し直した場合は既存行の個数だけを更新する。
        const line = {item_id:item.id,quantity:count};
        change({items:current(item.id) ? value.items.map(i=>i.item_id===item.id ? line : i) : [...value.items,line]});
        quantity(undefined);
    }

    return <>
        <div className="gift-row">
            <div className="gift-tabs">
                <button type="button" aria-pressed={shop} onClick={()=>reset(true,query)}>ショップ販売品</button>
                <button type="button" aria-pressed={!shop} onClick={()=>reset(false,query)}>全アイテム</button>
            </div>
            <input className="gift-search" type="search" value={query} placeholder="名前・効果で検索" aria-label="名前・効果で検索"
                onChange={e=>{setQuery(e.target.value);firstPage()}}/>
        </div>
        <div className="gift-row gift-filters">
            <select aria-label="アイテムの種類" value={category} onChange={e=>{setCategory(e.target.value);firstPage()}}>
                <option value="">すべての種類</option>
                {[...categories].map(([code,name])=><option key={code} value={code}>{name}</option>)}
            </select>
            <select aria-label="レア度" value={grade} onChange={e=>{setGrade(e.target.value);firstPage()}}>
                <option value="">全レア度</option>
                {Object.entries(rarities).map(([code,r])=><option key={code} value={code}>{r.label}</option>)}
            </select>
            <button type="button" disabled={!query && !category && !grade} onClick={()=>reset(shop)}>条件をクリア</button>
        </div>
        <div className="gift-pick">
            <div>
                <div className="gift-grid">
                    {visible.map(i=><button type="button" key={i.id} aria-pressed={item===i} onClick={()=>{select(i.id);quantity(undefined)}}>
                        <ItemArtwork item={i}/>
                        <b>{i.name}</b>
                        <small>{effectLabel(i)}</small>
                        {current(i.id) && <em>×{current(i.id)}</em>}
                    </button>)}
                </div>
                {!results.length && <div className="gift-empty">該当するアイテムがありません。
                    {shop && <p><button type="button" onClick={()=>reset(false,query)}>全アイテムから探す</button></p>}
                </div>}
                <div className="gift-pages">
                    <button type="button" disabled={!page} onClick={()=>{quantity(undefined);setPage(page-1)}} aria-label="前のページ">‹</button>
                    <span>{results.length}件　{results.length ? page+1 : 0} / {Math.ceil(results.length/pageSize)} ページ</span>
                    <button type="button" disabled={(page+1)*pageSize>=results.length} onClick={()=>{quantity(undefined);setPage(page+1)}} aria-label="次のページ">›</button>
                </div>
            </div>
            {item && <div className="gift-detail">
                <div className="gift-about" aria-live="polite">
                    <ItemArtwork item={item}/><div><small>{item.kind} ・ {rarities[item.rarity].label}</small><b>{item.name}</b></div>
                </div>
                <div className="gift-effects">
                    {item.effects.map((line,k)=><p key={k}>{line}</p>)}
                    {item.description && !item.effects.length && <p className="gift-description">{item.description}</p>}
                    <small>{item.price===null ? 'ショップ未販売' : '単品価格　'+item.price.toLocaleString()+' コイン'}</small>
                </div>
                <label htmlFor="gift-count">1人あたりの個数</label>
                <div className="gift-step">
                    <button type="button" aria-label="1個減らす" disabled={count<=1} onClick={()=>quantity(count-1)}>−</button>
                    <input id="gift-count" type="number" min="1" max="999" inputMode="numeric" value={count || ''} onChange={e=>quantity(Number(e.target.value))}/>
                    <button type="button" aria-label="1個増やす" disabled={count>=999} onClick={()=>quantity(count+1)}>＋</button>
                </div>
                {!valid && <small role="alert">1〜999個の整数を入力してください。</small>}
                <button type="button" className="gift-primary" onClick={put} disabled={!valid || current(item.id)===count || (!current(item.id) && value.items.length>=50)}>
                    {current(item.id) ? '個数を更新' : value.items.length>=50 ? '50種類まで追加できます' : '＋ 追加する'}
                </button>
            </div>}
        </div>
        <div className="gift-row gift-total"><h3>{blessing ? 'この段階の報酬' : '1人分のプレゼント'}</h3>
            <label>無償コイン <input type="number" min={0} max={1000000} inputMode="numeric" placeholder="0" value={value.coins||''}
                onChange={e=>change({coins:Number(e.target.value)})}/> 枚</label>
        </div>
        <GiftContents value={value} items={items} edit={edit} remove={id=>change({items:value.items.filter(i=>i.item_id!==id)})}
            empty={blessing ? 'アイテムを追加するか、無償コインの枚数を入力してください。' : undefined}/>
    </>;
}
