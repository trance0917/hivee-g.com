import axios from 'axios';
import {useEffect, useState} from 'react';
import {readSpiritTreeGrowth, treeAtLevel} from '../../map/spiritTreeGrowth';
import type {WarehouseUsage} from '../inventory/useWarehouseWarning';
import SocialDialog from '../social/SocialDialog';
import PanelGuide from '../guides/PanelGuide';
import TreeHistory from './TreeHistory';
import TreeOffering, {TreePreferences, type OfferingResult} from './TreeOffering';
import TreePortrait from './TreePortrait';
import TreeRequirements, {type TreeGoal} from './TreeRequirements';
import {growthHint, type OfferingStock} from './offeringSelection';
import './SpiritTreeDialog.css';

type Tree = {
    name:string; level:number;
    achievements:{mastery:number; count:number; total_exp:number; quantity:number};
} & ({is_home:false} | {
    is_home:true; exp:number; level_start:number; next_exp:number|null; preferences:OfferingStock['preferences']; goal:TreeGoal|null;
});
type Props = {hex:string; owner:number; close:()=>void; onUsage:(usage:WarehouseUsage)=>void};
const format = (n:number)=>n.toLocaleString('ja-JP');

function Details({tree, offer}:{tree:Tree; offer:()=>void}) {
    const growth = readSpiritTreeGrowth();
    const stage = treeAtLevel(growth, tree.level);
    const next = growth.find(row=>row.level>tree.level && row.column===0);
    const merit = tree.achievements;
    return <>
        <div className="tree-overview">
            <div className="tree-portrait"><TreePortrait level={tree.level}/></div>
            <div className="tree-growth">
                <p>{tree.name}</p>
                <h3>{stage?.name} <span>Lv. {tree.level}</span></h3>
                {tree.is_home && (tree.next_exp !== null ? <>
                    <progress aria-label="次のレベルまでの成長" value={tree.exp-tree.level_start} max={tree.next_exp-tree.level_start}/>
                    {/* 必要な素材が残っているときだけ奉納条件へ案内する。 */}
                    {tree.exp >= tree.next_exp ? <p><strong>必要EXP達成</strong>　{growthHint(tree.goal)}</p> :
                        <p>次のLvまで <strong>{format(tree.next_exp-tree.exp)} EXP</strong></p>}
                </> : <p>最高レベルです。奉納はあなたの功績に残ります。</p>)}
                {next && <p>Lv. {next.level} で「{next.name}」へ</p>}
            </div>
        </div>
        {/* 功績は累計を先に見せ、ほかの村では本人が貢献したことのある場合だけ表示する。 */}
        {(tree.is_home || merit.count>0 || merit.mastery>0) && <section className="tree-merit">
            <h3>あなたの功績 <small>この村での通算</small></h3>
            <dl>
                <div><dt>奉納EXP</dt><dd>{format(merit.total_exp)}</dd></div>
                <div><dt>奉納した品</dt><dd>{format(merit.quantity)}<small> 個</small></dd></div>
                <div><dt>奉納回数</dt><dd>{format(merit.count)}<small> 回</small></dd></div>
                <div><dt>熟練度貢献</dt><dd>{format(merit.mastery)}<small> pt</small></dd></div>
            </dl>
        </section>}
        {tree.is_home && <>
            {/* 最高レベルの村でも本人の功績を積み上げられるため、奉納口は残す。 */}
            <div className="tree-action">
                <p>{tree.next_exp === null ? '上限を超えたEXPは、上限解放後にも繰り越されません。' : '倉庫から奉納する品を選べます。'}</p>
                <button type="button" className="world-primary-button" onClick={offer}>奉納する</button>
            </div>
            <TreeRequirements goal={tree.goal}/>
            <TreePreferences preferences={tree.preferences}/>
        </>}
    </>;
}

export default function SpiritTreeDialog({hex, owner, close, onUsage}:Props) {
    const url = '/api/villages/'+encodeURIComponent(hex)+'/spirit-tree';
    const [tree, setTree] = useState<Tree>();
    const [failed, setFailed] = useState(false);
    const [revision, refresh] = useState(0);
    const [offering, setOffering] = useState(false);
    const [busy, setBusy] = useState(false);
    const [receipt, setReceipt] = useState<OfferingResult>();
    useEffect(()=>{
        const controller = new AbortController();
        setFailed(false);
        setTree(undefined);
        axios.get<Tree>(url, {signal:controller.signal, loadingScope:false}).then(({data})=>{
            if (!controller.signal.aborted) setTree(data);
        }).catch(()=>{if (!controller.signal.aborted) setFailed(true);});
        return ()=>controller.abort();
    }, [url, revision]);

    function done(result:OfferingResult) {
        // 受領後の読み直しだけが失敗しても、確定済みであることを伝え続ける。
        setReceipt(result);
        setOffering(false);
        onUsage(result.usage);
        window.dispatchEvent(new Event('hivee:tree-offered'));
        refresh(value=>value+1);
    }

    return <SocialDialog title={offering ? '精霊樹への奉納' : '精霊樹の詳細'} close={()=>{if (!busy) close();}}
        // 奉納数を選んだまま、祝福や倉庫との関係も読み返せる。
        help={<PanelGuide topic="offering" related={['terrain', 'storage', 'mastery']}/>}
        headerAction={!offering && tree ? <button type="button" className="px-2 py-1 text-xs text-emerald-900 underline underline-offset-4"
            onClick={()=>refresh(value=>value+1)}>更新</button> : undefined}>
        {offering && tree?.is_home ? <TreeOffering hex={hex} owner={owner} name={tree.name}
            onDone={done} onBusy={setBusy} onCancel={()=>{setOffering(false); refresh(value=>value+1);}}/> :
            <div className="spirit-tree-sheet">
                {receipt && <p className="tree-receipt" role="status">
                    {format(receipt.quantity)}個を奉納しました。功績 ＋{format(receipt.total_exp)} EXP
                    <span>　精霊樹 ＋{format(receipt.tree_exp)} EXP</span>
                    {receipt.after_level>receipt.before_level && <strong>　Lv. {receipt.before_level} → Lv. {receipt.after_level}</strong>}
                    {/* 再送時も今回の奉納で倉庫に入った品だけを表示する。 */}
                    {receipt.blessings.received.map(b=><span key={b.code} className="block">{b.name} ×{format(b.quantity)}（累計 {format(b.total)}個）</span>)}
                    {!receipt.blessings.received.length && <span className="block">今回は祝福がありませんでした。</span>}
                    {/* 品目とコインでは付与先が異なるため、達成ごとに分けて案内する。 */}
                    {receipt.blessings.gifts.map(g=><strong className="mt-1 block" key={(g.code ?? g.blessing)+g.threshold}>
                        {g.blessing} 累計{g.threshold}個達成
                        {g.items.length>0 && <span className="block">{g.items.map(i=>i.name+' ×'+format(i.quantity)).join('、')} を倉庫に届けました</span>}
                        {g.coins>0 && <span className="block">無償コイン {format(g.coins)}枚を残高に加えました</span>}
                    </strong>)}
                </p>}
                {failed ? <p role="alert">精霊樹を読み込めませんでした。<button type="button" className="underline" onClick={()=>refresh(v=>v+1)}>再読み込み</button></p>
                    : !tree ? <p role="status">精霊樹を読み込み中…</p> : <>
                        <Details tree={tree} offer={()=>{setReceipt(undefined); setOffering(true);}}/>
                        <TreeHistory url={url} home={tree.is_home}/>
                    </>}
            </div>}
    </SocialDialog>;
}
