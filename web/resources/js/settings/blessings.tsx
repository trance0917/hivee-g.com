import {useEffect, useRef, useState} from 'react';
import {createPortal} from 'react-dom';
import {createRoot} from 'react-dom/client';
import {GiftContents, GiftPicker, type GiftItem, type Line} from './GiftPicker';
import './gifts.css';
import './blessings.css';

type Milestone = {threshold:number; items:Line[]; coins:number};
type Props = {rows:Milestone[]; items:GiftItem[]; endpoint:string; token:string};
const empty = (m:Milestone) => !m.items.length && !m.coins;

// 一覧と分けて編集中の段階だけを保持。キャンセルした場合は他の段階も変更しない。
function Editor({initial, catalog, close, saved}: {
    initial:Milestone; catalog:Props; close:()=>void; saved:(row:Milestone)=>void;
}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const [value,setValue] = useState(initial);
    const [busy,setBusy] = useState(false);
    const [error,setError] = useState('');
    const [clear,setClear] = useState(false);
    const valid = Number.isInteger(value.coins) && value.coins>=0 && value.coins<=1000000;
    useEffect(()=>{dialog.current?.showModal()},[]);

    async function save() {
        if (busy || !valid) return;
        if (empty(value) && !clear) {setClear(true);return;}
        setBusy(true);
        setError('');
        try {
            const response = await fetch(catalog.endpoint+'/'+initial.threshold, {
                method:'PUT', headers:{'Content-Type':'application/json', 'Accept':'application/json','X-CSRF-TOKEN':catalog.token},
                // 名前や効果は表示専用。サーバーには品目ID、数量、枚数だけを送る。
                body:JSON.stringify({coins:value.coins,items:value.items.map(({item_id,quantity})=>({item_id,quantity}))}),
            });
            const data = await response.json();
            if (!response.ok || !data.ok) {
                setError(response.status===422 ? data.message : '保存できませんでした。ログイン状態を確認してください。');
                return;
            }
            saved(value);
        } catch {
            setError('保存結果を確認できませんでした。通信状態を確認して再度お試しください。');
        } finally {
            setBusy(false);
        }
    }

    return createPortal(<dialog ref={dialog} className="gift-dialog" aria-labelledby="blessing-title"
        onCancel={event=>{event.preventDefault(); if (!busy) close()}}>
        <header><h2 id="blessing-title">祝福 累計{initial.threshold}個の報酬</h2>
            <button type="button" disabled={busy} onClick={close} aria-label="閉じる">×</button>
        </header>
        <div className="gift-body">
            <fieldset disabled={busy}>
                <GiftPicker items={catalog.items} value={value} blessing change={patch=>{
                    setValue(current=>({...current,...patch}));setError('');setClear(false);
                }}/>
            </fieldset>
        </div>
        <footer className="blessing-footer">
            {(!valid || error || clear) && <div role="alert">{!valid ? '無償コインは0〜1,000,000枚の整数で入力してください。'
                : error || 'この段階を未設定に戻しますか？ 受取済みの記録は残ります。'}</div>}
            <small>{value.items.length}種類 ・ 無償コイン {value.coins.toLocaleString()}枚</small>
            <button type="button" disabled={busy} onClick={close}>キャンセル</button>
            <button type="button" className="gift-primary" disabled={busy || !valid || (empty(initial) && empty(value))} onClick={save}>
                {busy ? '保存中…' : clear ? '未設定に戻す' : '報酬を保存'}
            </button>
        </footer>
    </dialog>,document.body);
}

function Blessings(props:Props) {
    const [rows,setRows] = useState(props.rows);
    const [editing,edit] = useState<Milestone>();
    const [message,setMessage] = useState('');
    return <>
        {message && <p role="status">{message}</p>}
        <section className="blessing-list" aria-label="累計別の報酬">
            {rows.map(row=><div className="blessing-row" key={row.threshold}>
                <h2>累計 {row.threshold} 個</h2>
                <GiftContents items={props.items} value={row} empty="未設定"/>
                <button type="button" className={empty(row) ? 'primary' : ''} onClick={()=>{edit(row);setMessage('')}}
                    aria-label={'累計'+row.threshold+'個の報酬を編集'}>{empty(row) ? '＋ 報酬を設定' : '編集する'}</button>
            </div>)}
        </section>
        {editing && <Editor initial={editing} catalog={props} close={()=>edit(undefined)} saved={row=>{
            setRows(rows.map(old=>old.threshold===row.threshold ? row : old));
            setMessage('累計'+row.threshold+'個の報酬を'+(empty(row) ? '未設定に戻しました。' : '保存しました。'));
            edit(undefined);
        }}/>}
    </>;
}

const root = document.getElementById('blessing-editor');
if (root?.dataset.props) createRoot(root).render(<Blessings {...JSON.parse(root.dataset.props)}/>);
