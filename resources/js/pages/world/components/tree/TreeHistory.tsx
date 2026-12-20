import axios from 'axios';
import {useEffect, useState} from 'react';
import {readSpiritTreeGrowth, treeAtLevel, type SpiritTreeGrowth} from '../../map/spiritTreeGrowth';
import {ItemThumbnail} from '../ItemArtwork';
import type {OfferingItem} from './offeringSelection';

type Entry = {id:number; created_at:string; before_level:number; after_level:number} & (
    {kind:'level_up'} | {kind:'offering'; name:string; total_exp:number; tree_exp:number; quantity:number;
        items:(Omit<OfferingItem, 'available'> & {quantity:number})[]}
);
type Page = {events:Entry[]; next_before:number|null};
const filters = {milestones:'節目', offerings:'奉納', all:'すべて'};
type Filter = keyof typeof filters;
const time = new Intl.DateTimeFormat('ja-JP', {
    timeZone:'Asia/Tokyo', year:'numeric', month:'numeric', day:'numeric', hour:'2-digit', minute:'2-digit',
});

function RecordBody({entry, growth}:{entry:Entry; growth:SpiritTreeGrowth}) {
    if (entry.kind === 'level_up') {
        // 表示用の代替モデルが同じでも、本来の成長段階の変化は履歴に残す。
        const from = treeAtLevel(growth, entry.before_level);
        const to = treeAtLevel(growth, entry.after_level);
        return <div className="tree-milestone">
            {to?.modelStage && <img width={46} height={46} alt="" src={'/assets/images/trees/stage-'+to.modelStage+'.webp'}/>}
            <div><strong>Lv. {entry.before_level} → Lv. {entry.after_level}</strong>
                <p>{from && to && from.stage !== to.stage ? '「'+from.name+'」から「'+to.name+'」へ成長しました' : '精霊樹のレベルが上がりました'}</p>
            </div>
        </div>;
    }
    return <details>
        <summary>{entry.name}さんが{entry.quantity.toLocaleString()}個を奉納
            <strong> 功績 ＋{entry.total_exp.toLocaleString()} EXP</strong></summary>
        {/* 上限に達した回でも、実際に樹へ入った値と個人の功績を後から区別できる。 */}
        <p>精霊樹 ＋{entry.tree_exp.toLocaleString()} EXP</p>
        <ul>{entry.items.map(item=><li key={item.item_id}>
            <ItemThumbnail item={item} className="size-8"/>
            <span>{item.name}{item.preferred ? '（'+item.percent/100+'倍）' : ''}</span>
            <span>{item.quantity.toLocaleString()}個 × {item.unit_exp.toLocaleString()} EXP</span>
        </li>)}</ul>
    </details>;
}

function Entries({url, filter, mine}:{url:string; filter:Filter; mine:boolean}) {
    const [rows, setRows] = useState<Entry[]>([]);
    const [next, setNext] = useState<number|null>(null);
    const [request, load] = useState<{before?:number}>({});
    const [status, setStatus] = useState<'loading'|'ready'|'error'>('loading');
    const growth = readSpiritTreeGrowth();
    useEffect(()=>{
        const controller = new AbortController();
        setStatus('loading');
        axios.get<Page>(url+'/history', {
            signal:controller.signal, loadingScope:false,
            params:{filter, mine:mine ? 1 : 0, before:request.before},
        }).then(({data})=>{
            if (controller.signal.aborted) return;
            setRows(previous=>request.before ? [...previous, ...data.events] : data.events);
            setNext(data.next_before);
            setStatus('ready');
        }).catch(()=>{if (!controller.signal.aborted) setStatus('error');});
        return ()=>controller.abort();
    },[url, filter, mine, request]);
    return <>
        <ol className="tree-entries">{rows.map(entry=><li key={entry.id}>
            <time dateTime={entry.created_at}>{time.format(new Date(entry.created_at))}</time>
            <RecordBody entry={entry} growth={growth}/>
        </li>)}</ol>
        {status === 'loading' && <p role="status">歴史を読み込み中…</p>}
        {status === 'error' && <p role="alert">歴史を読み込めませんでした。<button type="button" onClick={()=>load({...request})}>再読み込み</button></p>}
        {status === 'ready' && !rows.length && <p>{mine ? 'あなたの奉納はまだありません。' :
            filter === 'milestones' ? 'レベルが上がると、ここに成長の記録が残ります。' : 'まだ記録がありません。'}</p>}
        {status === 'ready' && next !== null && <button type="button" onClick={()=>load({before:next})}>さらに前の記録を見る</button>}
    </>;
}

export default function TreeHistory({url, home}:{url:string; home:boolean}) {
    const [filter, setFilter] = useState<Filter>('milestones');
    const [mine, setMine] = useState(false);
    return <section className="tree-history" aria-label="精霊樹の歴史">
        <h3>精霊樹の歴史</h3>
        {home ? <div className="tree-filters">
            <div role="group" aria-label="歴史の種類">
                {(Object.keys(filters) as Filter[]).map(value=><button key={value} type="button"
                    aria-pressed={filter===value} onClick={()=>{setFilter(value); setMine(false);}}>{filters[value]}</button>)}
            </div>
            <label><input type="checkbox" checked={mine} onChange={event=>{
                setMine(event.target.checked);
                if (event.target.checked) setFilter('offerings');
            }}/>自分の奉納だけ</label>
        </div> : <p>この村の成長の節目を見られます。個別の奉納は村内限定です。</p>}
        {/* 絞り込みのたびに前の一覧・読み込み位置を破棄し、対象の全期間から探す。 */}
        <Entries key={[url, home, filter, mine].join(':')} url={url} filter={home ? filter : 'milestones'} mine={home && mine}/>
    </section>;
}
