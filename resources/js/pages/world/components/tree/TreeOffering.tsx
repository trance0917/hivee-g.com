import {useEffect, useRef, useState} from 'react';
import axios from 'axios';
import {ItemThumbnail} from '../ItemArtwork';
import {rarities} from '../itemRarity';
import {orderReference} from '../shop/shopTypes';
import {MAX_TYPES, offeringKey, summarize, type OfferingItem, type OfferingStock} from './offeringSelection';
import TreeRequirements from './TreeRequirements';
import './TreeOffering.css';

export type OfferingResult = {
    blessings:{
        received:{code:string; name:string; quantity:number; total:number}[];
        gifts:{blessing:string; code?:string; threshold:number; coins:number; items:{name:string; quantity:number}[]}[];
    };
    ok:true; total_exp:number; tree_exp:number; quantity:number; before_level:number; after_level:number;
    usage:{used:number; capacity:number};
};
type Props = {
    hex:string; owner:number; name:string;
    onDone:(result:OfferingResult)=>void; onBusy:(value:boolean)=>void; onCancel:()=>void;
};
const format = (value:number|bigint) => value.toLocaleString('ja-JP');
const periodEnd = new Intl.DateTimeFormat('ja-JP', {timeZone:'Asia/Tokyo', month:'numeric', day:'numeric', hour:'2-digit', minute:'2-digit'});

// 詳細画面と倉庫で全村共通の4品を案内する。収納品を取得した倉庫画面だけ在庫の有無を添える。
export function TreePreferences({preferences, items}:Pick<OfferingStock,'preferences'> & {items?:OfferingItem[]}) {
    if (!preferences.length) return null;
    const end = preferences[0].ends_at;
    // 表示する倍率は案内のみ。確認と送信にはサーバーが算出した補正後の単価をそのまま使う。
    return <div className="tree-preferences">
        <div className="tree-preferences-title">
            <strong>今の好み <small>全村共通・5日ごと</small></strong>
            <small>次の切り替え　<time dateTime={end}>{periodEnd.format(new Date(end))}（日本時間）</time></small>
        </div>
        <ul aria-label="精霊樹の好み">
            {preferences.map(favorite=>{
                const missing = items && !items.some(item=>item.item_id === favorite.item_id && item.available !== '0');
                return <li key={favorite.item_id}>
                    <ItemThumbnail item={favorite} className="size-9"/>
                    <div>
                        <span className="offering-mark" data-percent={favorite.percent}>{favorite.percent / 100}倍</span>
                        {missing && <small>在庫なし</small>}
                        <strong>{favorite.name}</strong>
                    </div>
                </li>;
            })}
        </ul>
    </div>;
}

// 土地1マスごとに1票。倉庫の残数と混同しないよう「累計」で統一する。
function Blessings({lands,rewards}: OfferingStock['blessings']) {
    const cells = lands.reduce((n,l)=>n+l.cells, 0);
    return <details className="my-2 rounded border border-amber-800/30 bg-amber-50/60 px-3 py-2 text-sm">
        <summary className="cursor-pointer font-semibold text-emerald-900">精霊樹の祝福と累計報酬</summary>
        <p className="my-2">奉納品1個につき、ノーマルは10％、レアは80％で祝福1個。スーパーレアは2個、エピックは10個確定です。</p>
        <p>中心を含む土地から、祝福1個ごとに1マスを抽選します。</p>
        <ul className="my-2">
            {lands.map(l=><li key={l.code} className="flex flex-wrap items-center gap-2 border-b border-amber-800/15 py-1.5">
                <ItemThumbnail item={{code:l.code, category:'harvest', rarity:'normal'}} className="size-9"/>
                <strong>{l.name}</strong>
                <span className="text-stone-600">{l.cells ? l.cells+'/'+cells : '他の村'}</span>
                <span className="ml-auto">累計 {format(l.total)}個</span>
                {l.awarded.length>0 && <small className="w-full text-right">受取済み　{l.awarded.join('・')}個</small>}
            </li>)}
        </ul>
        <p>地形ごとに各段階で1回、アイテムは倉庫に届き、無償コインは残高に加わります。移籍しても累計は残ります。</p>
        {rewards.map(r=><div className="flex gap-3 border-b border-amber-800/15 py-1.5" key={r.threshold}>
            <span className="w-14 shrink-0">{r.threshold}個</span>
            <div className="flex min-w-0 flex-1 flex-wrap justify-end gap-x-3 gap-y-1 text-right">
                {r.coins>0 && <strong className="text-amber-900">無償コイン {format(r.coins)}枚</strong>}
                {r.items.map(item=><span key={item.item_id}>{item.name} ×{format(item.quantity)}</span>)}
                {!r.coins && !r.items.length && <span>報酬未定</span>}
            </div>
        </div>)}
        {rewards.some(r=>!r.coins && !r.items.length) && <small>未定の段階も記録され、報酬が決まった後の最初の奉納で受け取れます。</small>}
    </details>;
}

function ItemLabel({item}: {item:OfferingItem}) {
    // ボス素材と収穫物は同じグレードでも別枠。画像の枠色だけに依存せず、確認時にも分類を残す。
    return <>
        <strong>{item.name}</strong>
        {item.preferred && <span className="offering-mark" data-percent={item.percent}>{item.percent / 100}倍適用済み</span>}
        <small className="offering-source" data-source={item.source}>
            {item.source === 'boss' ? 'ボス素材' : '収穫物'}・{rarities[item.rarity].label}
        </small>
    </>;
}

function QuantityRow({item, input, limit, full, change}:{
    item:OfferingItem; input:string; limit:number; full:boolean; change:(value:string)=>void;
}) {
    const value = Number(input);
    const invalid = value > limit;
    // 他の品で必要数を満たした後でも、上限を超えた入力自体は修正できるようにする。
    const disabled = !value && (full || !limit);
    // 貼り付けた数量が在庫を超えても、勝手に別の数量に変えて確定しない。
    return <li className="offering-row" data-selected={value > 0}>
        <ItemThumbnail item={item} className="size-10"/>
        <div className="min-w-0 break-all">
            <ItemLabel item={item}/>
            <small>在庫 {format(BigInt(item.available))}個　{item.source === 'boss' ? '選択上限 '+format(limit)+'個' : '1個 '+format(item.unit_exp)+' EXP'}</small>
        </div>
        <div className="offering-quantity">
            <button type="button" aria-label={item.name+'を1個減らす'} disabled={!value || invalid}
                onClick={()=>change(String(value - 1))}>−</button>
            <input type="text" inputMode="numeric" aria-label={item.name+'の奉納数'} aria-invalid={invalid}
                placeholder="0" disabled={disabled} value={input} onFocus={event=>event.currentTarget.select()}
                onChange={event=>{
                    const digits = event.target.value.normalize('NFKC');
                    if (/^\d*$/.test(digits)) change(digits.replace(/^0+/, ''));
                }}/>
            <button type="button" aria-label={item.name+'を1個増やす'} disabled={disabled || value >= limit}
                onClick={()=>change(String(value + 1))}>＋</button>
            <button type="button" aria-label={item.name+'を最大数にする'} disabled={disabled || value === limit}
                onClick={()=>change(String(limit))}>最大</button>
        </div>
        {invalid && <small className="offering-error" role="alert">
            {limit ? format(limit)+'個以内で入力してください。' : '同じグレードのボス素材が必要数を超えています。'}
        </small>}
    </li>;
}

export default function TreeOffering(props:Props) {
    // 同じ画面で所属村やユーザーが替わっても、前に選んだ品を持ち越さない。
    return <OfferingForm key={props.owner+':'+props.hex} {...props}/>;
}

function OfferingForm({hex, owner, name, onDone, onBusy, onCancel}:Props) {
    const url = '/api/villages/'+encodeURIComponent(hex)+'/spirit-tree/offerings';
    const [stock, setStock] = useState<OfferingStock>();
    const [revision, reload] = useState(0);
    const [error, fail] = useState('');
    const [loading, setLoading] = useState(true);
    const [query, search] = useState('');
    const [quantities, select] = useState<Record<number,string>>({});
    const [confirming, confirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const sending = useRef(false);
    const heading = useRef<HTMLHeadingElement>(null);
    useEffect(()=>{
        const controller = new AbortController();
        setLoading(true);
        axios.get<OfferingStock>(url, {signal:controller.signal, loadingScope:false})
            .then(({data})=>{ if (!controller.signal.aborted) setStock(data); })
            .catch(()=>{ if (!controller.signal.aborted) fail('奉納できる品を取得できませんでした。'); })
            .finally(()=>{ if (!controller.signal.aborted) setLoading(false); });
        return ()=>controller.abort();
    },[revision, url]);
    useEffect(()=>{
        // 一覧を下まで見てからでも、確認画面の村名と注意書きから読み始められるようにする。
        if (!loading) heading.current?.focus();
    },[confirming, loading]);

    const summary = summarize(stock, quantities);
    const filtered = summary.items.filter(item=>item.name.includes(query.trim()))
        .sort((a,b)=>Number(b.source === 'boss')-Number(a.source === 'boss') || b.percent-a.percent);
    async function send() {
        if (sending.current || !stock?.enabled || !confirming || !summary.valid) return;
        sending.current = true;
        setBusy(true);
        onBusy(true);
        fail('');
        const key = offeringKey(owner, hex, stock.previous_transfer, summary.lines);
        let result:OfferingResult;
        try {
            // 応答を受け取れなかった場合は、同じ品・数量・単価の再試行に同じUUIDを使う。
            const reference = sessionStorage.getItem(key) || orderReference();
            sessionStorage.setItem(key, reference);
            // 確認中に村の成長が進んだ場合、別の節目への奉納にすり替えない。再送の受付番号は維持する。
            const {data} = await axios.post<OfferingResult>(url, {
                previous_transfer:stock.previous_transfer, next_milestone:stock.next_milestone,
                reference, items:summary.lines,
            }, {loadingScope:false});
            if (!data?.ok) throw new Error();
            result = data;
            sessionStorage.removeItem(key);
        } catch (cause) {
            const response = axios.isAxiosError(cause) ? cause.response : undefined;
            if (response && [409,422].includes(response.status)) {
                // 在庫・評価・所属が変わった場合、最新値に自動置換して送り直さない。
                sessionStorage.removeItem(key);
                fail(response.data?.message || '奉納内容が変わりました。改めて選んでください。');
                confirm(false);
                select({});
                search('');
                setStock(undefined);
                reload(n=>n+1);
            } else {
                fail(response?.data?.message || '奉納の結果を確認できませんでした。同じ内容でもう一度お試しください。');
            }
            return;
        } finally {
            sending.current = false;
            setBusy(false);
            onBusy(false);
        }
        onDone(result);
    }

    return <section className="tree-offering" aria-label="精霊樹への奉納" aria-busy={busy || loading}>
        <h3 ref={heading} tabIndex={-1}>{name}の精霊樹に奉納</h3>
        {loading ? <p role="status">倉庫を確認中…</p> : stock && <>
            {/* 受付停止はサーバーの設定に従う。最大レベルでも功績を積み上げられる。 */}
            {!stock.enabled && <p className="offering-trial">現在、奉納を受け付けていません。内容の確認までは可能です。倉庫の品は減りません。</p>}
            {summary.preview && <div className="offering-progress">
                {summary.valid && <strong>今回の選択を含めた見込み</strong>}
                <TreeRequirements goal={summary.preview}/>
                <p>今回の品は、Lv. {summary.preview.level} より先の奉納条件には数えません。</p>
                {summary.preview.rows.some(row=>row.source === 'boss') &&
                    <p>ボス素材は同じグレードで合計し、必要数まで奉納できます。奉納数に含まれ、EXPは付きません。</p>}
            </div>}
            {!confirming && <TreePreferences preferences={stock.preferences} items={stock.items}/>}
            {!confirming && <Blessings {...stock.blessings}/>}
            {confirming ? <>
                <p>{name}への奉納内容を確認してください。</p>
                <ul className="offering-list" aria-label="奉納する品">
                    {summary.rows.map(({item, quantity})=><li key={item.item_id} className="offering-row">
                        <ItemThumbnail item={item} className="size-10"/>
                        <div className="min-w-0 break-all"><ItemLabel item={item}/>
                            <small>{format(item.unit_exp)} EXP × {format(quantity)}個</small></div>
                        <strong className="offering-subtotal">＋{format(item.unit_exp * quantity)} EXP</strong>
                    </li>)}
                </ul>
            </> : !summary.items.length ? <p>倉庫に奉納できる品がありません。</p> : <>
                <p>倉庫から奉納する品と個数を選んでください。</p>
                {summary.items.length > 8 && <input className="offering-search" type="search" placeholder="品名で絞り込み"
                    aria-label="奉納する品を検索" value={query} onChange={e=>search(e.target.value)}/>}
                {filtered.length ? <ul className="offering-list" aria-label="倉庫の奉納できる品">
                    {filtered.map(item=><QuantityRow key={item.item_id} item={item} input={quantities[item.item_id] ?? ''}
                        limit={summary.limitFor(item)} full={summary.rows.length >= MAX_TYPES}
                        change={value=>select(previous=>({...previous,[item.item_id]:value === '0' ? '' : value}))}/>)}
                </ul> : <p>該当する品はありません。</p>}
                {summary.rows.length >= MAX_TYPES && <p>1回に奉納できるのは{MAX_TYPES}種類までです。</p>}
            </>}
            {summary.items.length > 0 && <div className="offering-total" aria-live="polite">
                {summary.rows.length && !summary.valid ? <span>入力した数量を確認してください。</span> : <>
                    <span>{summary.rows.length}種類　計{format(summary.quantity)}個</span>
                    <dl>
                        <div><dt>あなたの功績</dt><dd>＋{format(summary.exp)} EXP</dd></div>
                        <div><dt>精霊樹（見込み）</dt><dd>＋{format(summary.treeExp)} EXP</dd></div>
                    </dl>
                    {summary.blocked && stock.exp + summary.exp >= summary.blocked.target_exp ?
                        <p>Lv. {summary.blocked.level} の必要EXPに届いても、奉納条件を満たすまでLv. {summary.blocked.level - 1} で止まります。</p> :
                        stock.remaining_exp === 0 && !summary.preview && <p>精霊樹は最高レベルです。</p>}
                    {summary.treeExp < summary.exp && <p>上限を超える{format(summary.exp - summary.treeExp)} EXPは、あなたの功績にのみ残ります。</p>}
                    {confirming && stock.enabled && summary.treeExp > 0 && <p>確定前にほかの人が奉納すると、精霊樹に入るEXPが減る場合があります。</p>}
                </>}
            </div>}
            {confirming && stock.enabled && <p className="offering-error">確定すると、倉庫から上記の品が計{format(summary.quantity)}個減ります。奉納は取り消せません。</p>}
        </>}
        {error && <p role="alert" className="offering-error">{error}</p>}
        <div className="offering-actions">
            <button type="button" disabled={busy} onClick={()=>{ if (confirming) {confirm(false); fail('');} else onCancel(); }}>
                {confirming ? '選び直す' : '戻る'}
            </button>
            {!loading && !stock && <button type="button" onClick={()=>{fail(''); reload(n=>n+1);}}>再読み込み</button>}
            {stock && summary.items.length > 0 && (!confirming || stock.enabled) &&
                <button type="button" className="world-primary-button" disabled={!summary.valid || busy}
                    onClick={()=>{ if (confirming) void send(); else {fail(''); confirm(true);} }}>
                    {busy ? '奉納中…' : confirming ? '奉納を確定' : '内容を確認'}
                </button>}
        </div>
    </section>;
}
