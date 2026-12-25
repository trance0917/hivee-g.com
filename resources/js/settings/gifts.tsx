import {useEffect, useRef, useState} from 'react';
import {createPortal} from 'react-dom';
import {createRoot} from 'react-dom/client';
import {GiftContents, GiftPicker, type Contents, type GiftItem} from './GiftPicker';
import './gifts.css';

type Recipient = {id:number; name:string|null; text_id:string|null};
type Template = {name:string; contents:Contents};
type Props = {endpoint:string; token:string; items:GiftItem[]; recipient:Recipient|null; templates:Template[]};
const empty:Contents = {title:'', message:'', coins:0, items:[]};
const weekdays = [...'日月火水木金土'];
const userLabel = (u:Recipient) => (u.name || '名前未設定')+(u.text_id ? ' @'+u.text_id : '')+'（#'+u.id+'）';
const labelDate = (s:string) => s.replace('T',' ');
const dayNumber = (s:string) => new Date(s+'T00:00:00Z').getUTCDay();
const jst = () => new Date(Date.now()+9*3600000).toISOString().slice(0,16);

function RecipientField({endpoint,person,choose}:{endpoint:string; person:Recipient|null; choose:(user:Recipient|null)=>void}) {
    const [query,set] = useState('');
    const [users,list] = useState<Recipient[]>([]);
    const [status,info] = useState('');
    // 検索中に宛先を変えても、前のリクエストの結果は表示しない。
    useEffect(()=>{
        const q = query.trim();
        if (person || !q) return;
        const controller = new AbortController();
        const timer = setTimeout(async()=>{
            try {
                const res = await fetch(endpoint+'/recipients?q='+encodeURIComponent(q),{signal:controller.signal,headers:{Accept:'application/json'}});
                if (!res.ok) throw new Error();
                const rows:Recipient[] = await res.json();
                if (!controller.signal.aborted) {list(rows);info(rows.length?'':'該当するユーザーがいません。')}
            } catch {if (!controller.signal.aborted) info('検索できませんでした。入力を確認してください。')}
        },250);
        return ()=>{controller.abort();clearTimeout(timer)};
    },[person,query,endpoint]);
    if (person) return <div className="gift-row"><strong>{userLabel(person)}</strong><button type="button" onClick={()=>choose(null)}>変更</button></div>;
    return <div>
        <input type="search" className="gift-wide" aria-label="配布先を検索" value={query} placeholder="表示名・@公開ID・#内部ID で検索"
            onChange={e=>{set(e.target.value);list([]);info(e.target.value.trim()?'検索中…':'')}}/>
        <small aria-live="polite">{status}</small>
        {users.map(user=><button className="gift-wide" key={user.id} type="button" onClick={()=>{choose(user);set('');list([]);info('')}}>{userLabel(user)}</button>)}
    </div>;
}

function Composer({props, close, templates, saved}:{props:Props; close:()=>void; templates:Template[]; saved:(t:Template)=>void}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const scroll = useRef<HTMLDivElement>(null);
    const [reference] = useState(()=>crypto.randomUUID());
    const [contents,update] = useState<Contents>(empty);
    const [person,choose] = useState<Recipient|null>(props.recipient);
    const [all,everyone] = useState(false);
    const [confirmed,confirmAll] = useState(false);
    const [mode,schedule] = useState('now');
    const [day,date] = useState(jst().slice(0,10));
    const [time,hour] = useState('09:00');
    const [last,end] = useState('');
    const [limited,limit] = useState(false);
    const [deadline,expire] = useState('');
    const [review,preview] = useState(false);
    const [template,naming] = useState(false);
    const [name,setName] = useState('');
    const [notice,notify] = useState('');
    const [error,fail] = useState('');
    const [busy,sending] = useState(false);
    const [pickerKey,reset] = useState(0);
    const weekly = mode==='weekly';
    const start = day+'T'+time;
    const weekday = dayNumber(day);
    const when = mode==='now' ? '今すぐ' : weekly ? '毎週'+weekdays[weekday]+'曜日 '+time+'（初回 '+day+'）' : labelDate(start);
    const deadlineText = !limited ? '無期限' : (weekly?'初回 ':'')+labelDate(deadline)+(weekly?'（毎週同じ間隔で更新）':'');
    useEffect(()=>{dialog.current?.showModal()},[]);
    useEffect(()=>{scroll.current?.scrollTo(0,0)},[review]);

    function change(patch:Partial<Contents>) {
        update(v=>({...v,...patch}));fail('');notify('');
    }
    function chooseWeekday(n:number) {
        // 曜日を指定したら、選択中の日付以降で最初に該当する日を初回にする。
        const from = day || jst().slice(0,10);
        const d = new Date(from+'T00:00:00Z');
        d.setUTCDate(d.getUTCDate()+(n-d.getUTCDay()+7)%7);
        date(d.toISOString().slice(0,10));
    }
    function check(contentOnly=false) {
        if (!contents.title.trim()) return 'タイトルを入力してください。';
        if (!Number.isInteger(contents.coins) || contents.coins<0 || contents.coins>1000000) return '無償コインは0〜1,000,000枚の整数で指定してください。';
        if (!contents.items.length && !contents.coins) return 'アイテムを追加するか、無償コインの枚数を入力してください。';
        if (contentOnly) return '';
        if (!all && !person) {
            dialog.current?.querySelector<HTMLInputElement>('input[aria-label="配布先を検索"]')?.focus();
            return '配布先のユーザーを選んでください。';
        }
        if (mode!=='now' && (!day || !time || start<=jst())) return '初回の配布日時を現在より後にしてください。';
        if (weekly && last && last<day) return '繰り返しの終了日は初回配布日以降にしてください。';
        if (limited && (!deadline || deadline<=(mode==='now'?jst():start))) return '受取期限を配布日時より後にしてください。';
        return '';
    }
    function load(index:string) {
        if (index==='') return;
        const t = templates[Number(index)];
        if (t.contents.items.some(line=>!props.items.some(i=>i.id===line.item_id))) {
            fail('現在配布できない品目があるため、このテンプレートは使えません。');return;
        }
        if ((contents.title || contents.items.length || contents.coins || contents.message) && !window.confirm('編集中のタイトルと内容を置き換えますか？')) return;
        update({...t.contents,message:t.contents.message??''});reset(n=>n+1);
        fail('');notify('「'+t.name+'」の内容を読み込みました。宛先・日時は変わりません。');
    }
    async function submit(asTemplate:boolean) {
        if (busy) return;
        const reason = check(asTemplate);
        if (reason) {fail(reason);return}
        if (asTemplate && !name.trim()) {fail('テンプレート名を入力してください。');return}
        if (!asTemplate && (!review || (all && !confirmed))) return;
        sending(true);fail('');notify('');
        try {
            // テンプレート保存では配布先を送らない。通信失敗後の再送にも同じ受付番号を使う。
            const body = asTemplate ? {...contents,name} : {...contents,reference,audience:all?'all':'one',user_id:all?null:person?.id,
                confirm_all:all && confirmed, mode, starts_at:mode!=='now'?start:null, last_on:weekly?last||null:null, expires_at:limited?deadline:null};
            const res = await fetch(props.endpoint+(asTemplate?'/templates':''),{method:'POST',body:JSON.stringify(body),
                headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':props.token}});
            if (!res.ok) {
                const response = await res.json().catch(()=>({}));
                fail(response.errors ? String(Object.values(response.errors).flat()[0]) : '登録できませんでした。接続と入力内容を確認してください。');
                sending(false);return;
            }
            if (asTemplate) {
                const t:Template = await res.json();
                saved(t);notify('「'+t.name+'」を保存しました。');naming(false);setName('');sending(false);
            } else {
                window.location.assign(props.endpoint);
            }
        } catch {fail('通信結果を確認できませんでした。このまま再試行できます。');sending(false)}
    }

    return createPortal(<dialog ref={dialog} className="gift-dialog" aria-labelledby="gift-heading" onCancel={e=>{e.preventDefault();if(!busy)close()}}>
        <header><h2 id="gift-heading">{review?'プレゼントの確認':'プレゼントの作成'}</h2>
            <button type="button" disabled={busy} onClick={close} aria-label="閉じる">×</button></header>
        <div className="gift-body" ref={scroll}>
            <fieldset disabled={busy} hidden={review}>
                <div className="gift-row gift-heading">
                    <label>タイトル<input value={contents.title} maxLength={80} placeholder="例　週末の冒険応援セット" onChange={e=>change({title:e.target.value})}/></label>
                    <label>テンプレート<select value="" onChange={e=>load(e.target.value)} disabled={!templates.length}>
                        <option value="">{templates.length?'保存した内容を呼び出す':'保存済みの設定なし'}</option>
                        {templates.map((t,k)=><option key={t.name} value={k}>{t.name}</option>)}
                    </select></label>
                </div>
                <label>メッセージ（任意）<textarea rows={2} maxLength={500} placeholder="受け取る人に表示するメッセージ" value={contents.message} onChange={e=>change({message:e.target.value})}/></label>
                <GiftPicker key={pickerKey} value={contents} change={change} items={props.items}/>
                <h3 className="gift-rule">配布先</h3>
                <div className="gift-tabs">
                    <button type="button" aria-pressed={!all} onClick={()=>everyone(false)}>個人</button>
                    <button type="button" aria-pressed={all} onClick={()=>everyone(true)}>全ユーザー</button>
                </div>
                {all?<small>各回の配布時点で登録済みのユーザーが対象です。</small>:<RecipientField endpoint={props.endpoint} person={person} choose={choose}/>}
                <h3 className="gift-rule">配布日時（日本時間）</h3>
                <div className="gift-tabs">{[['now','今すぐ'],['once','日時指定・1回'],['weekly','毎週']].map(([id,label])=>
                    <button type="button" key={id} aria-pressed={mode===id} onClick={()=>schedule(id)}>{label}</button>)}</div>
                {mode!=='now' && <div className="gift-row gift-times">
                    {weekly && <label>曜日<select value={Number.isNaN(weekday)?'':weekday} onChange={e=>chooseWeekday(Number(e.target.value))}>
                        {weekdays.map((w,k)=><option key={k} value={k}>{w}曜日</option>)}</select></label>}
                    <label>{weekly?'初回配布日':'配布日'}<input type="date" min={jst().slice(0,10)} value={day} onChange={e=>date(e.target.value)}/></label>
                    <label>配布時刻<input type="time" value={time} onChange={e=>hour(e.target.value)}/></label>
                    {weekly && <label>終了日（任意）<input type="date" min={day} value={last} onChange={e=>end(e.target.value)}/></label>}
                </div>}
                {weekly && <small>終了日を空欄にすると、停止するまで毎週配布します。</small>}
                <h3 className="gift-rule">受取期限（日本時間）</h3>
                <div className="gift-row">
                    <div className="gift-tabs">
                        <button type="button" aria-pressed={!limited} onClick={()=>limit(false)}>無期限</button>
                        <button type="button" aria-pressed={limited} onClick={()=>limit(true)}>日時指定</button>
                    </div>
                    {limited && <label>{weekly?'初回の期限':'受取期限'}<input type="datetime-local" value={deadline} onChange={e=>expire(e.target.value)}/></label>}
                </div>
                {weekly && limited && <small>2回目以降の期限も、初回と同じ曜日・時刻に1週間ずつ繰り返します。</small>}
                <p className="gift-hint">ガイドの「デイリーと贈り物」から、1人につき各回1回受け取れます。</p>
            </fieldset>
            {review && <div className="gift-review">
                <h3>{contents.title}</h3><p>{contents.message}</p>
                <h3 className="gift-rule">1人分のプレゼント</h3>
                <GiftContents items={props.items} value={contents}/>
                <dl>
                    <dt>配布先</dt><dd>{all?'配布時点の全ユーザー':person && userLabel(person)}</dd>
                    <dt>配布日時</dt><dd>{when}{weekly && (last?'　'+last+' まで':'　停止するまで')}</dd>
                    <dt>受取期限</dt><dd>{deadlineText}</dd>
                </dl>
                <small>日時はすべて日本時間です。配布済みのプレゼントは取り消せません。</small>
                {/* 選択ミスで全員配布しないよう確認欄を独立させる。 */}
                {all && <label className="gift-confirm"><input type="checkbox" checked={confirmed} disabled={busy} onChange={e=>confirmAll(e.target.checked)}/>
                    {weekly?'毎週、全ユーザーに配布することを確認しました':'全ユーザーに配布することを確認しました'}</label>}
            </div>}
        </div>
        <footer>
            {notice && <p role="status">{notice}</p>}{error && <p role="alert">{error}</p>}
            {template ? <>
                <small>タイトル・メッセージ・無償コイン・アイテムを保存します。</small>
                <div className="gift-row">
                    <input aria-label="テンプレート名" value={name} placeholder="テンプレート名" maxLength={80} onChange={e=>setName(e.target.value)}/>
                    <button disabled={busy} onClick={()=>{naming(false);fail('')}}>戻る</button>
                    <button className="gift-primary" disabled={busy} onClick={()=>submit(true)}>保存</button>
                </div>
            </> : <div className="gift-row">
                <button disabled={busy} onClick={()=>{fail('');notify('');if(review)preview(false);else naming(true)}}>
                    {review?'編集に戻る':'テンプレートとして保存'}
                </button>
                {review ? <button className="gift-primary" disabled={busy || (all && !confirmed)} onClick={()=>submit(false)}>
                    {busy?'登録中…':mode==='now'?'今すぐ配布する':weekly?'毎週の配布を予約':'1回の配布を予約'}</button>
                    : <button className="gift-primary" onClick={()=>{const msg=check();fail(msg);notify('');if(!msg){confirmAll(false);preview(true)}}}>確認へ進む</button>}
            </div>}
        </footer>
    </dialog>,document.body);
}

function Gifts(props:Props) {
    const [open,show] = useState(!!props.recipient);
    const [templates,set] = useState(props.templates);
    return <><button type="button" className="primary" onClick={()=>show(true)}>＋ プレゼントを作成</button>
        {open && <Composer props={props} close={()=>show(false)} templates={templates} saved={t=>set(list=>[t,...list])}/>}</>;
}

const root = document.getElementById('gift-editor');
if (root?.dataset.props) createRoot(root).render(<Gifts {...JSON.parse(root.dataset.props)}/>);
