import axios from 'axios';
import {useCallback, useRef, useState} from 'react';

// 旧ブラウザに保存した絞り込みだけを初回に移行する。下書きや本文は端末外に保存しない。
function legacy(key:string):string[]|null {
    try {
        const keys:unknown = JSON.parse(localStorage.getItem(key) ?? 'null');
        if (Array.isArray(keys)) return keys.filter(k=>typeof k === 'string' &&
            /^(global|normal|village|(?:direct|plaza|boss):[1-9]\d{0,18})$/.test(k)).slice(-200);
    } catch { /* ブラウザ保存を利用できなくてもサーバー設定を読む。 */ }
    return null;
}

export function useChatPreferences(owner?:number, village?:number) {
    const storageKey = `hivee.chat.hidden.${owner}.${village}`;
    const [hidden,setHidden] = useState(()=>new Set<string>(owner ? ['global','normal'] : []));
    const [loaded,setLoaded] = useState(!owner);
    const [failure,setFailure] = useState('');
    const pending = useRef(0);
    const saved = useRef<string[]>(['global','normal']);
    const queue = useRef(Promise.resolve());
    const save = useCallback((change:{initial:string[]}|{room:string;hidden:boolean})=>{
        // 連続操作を順番に確定し、遅れて届いた応答で後の選択を戻さない。
        pending.current++;
        queue.current = queue.current.then(async()=>{
            try {
                const {data} = await axios.put<{hidden:string[]}>('/api/chat/preferences', change,
                    {loadingScope:false, headers:{'X-World-User-Id':String(owner)}});
                saved.current = data.hidden;
                if ('initial' in change) {
                    try { localStorage.removeItem(storageKey); } catch { /* 移行済みなら次回もサーバーを優先 */ }
                }
            } catch {
                setFailure('表示設定を保存できませんでした。もう一度選んでください。');
            } finally {
                if (--pending.current === 0) setHidden(new Set(saved.current));
            }
        });
    },[owner,storageKey]);

    const sync = useCallback((server:string[]|null)=>{
        if (pending.current) return;
        setLoaded(true);
        if (server !== null) {
            saved.current = server;
            setHidden(new Set(server));
        } else {
            const initial = legacy(storageKey);
            if (initial) {
                setHidden(new Set(initial));
                save({initial});
            }
        }
    },[save,storageKey]);

    function toggle(key:string) {
        const next = new Set(hidden);
        if (next.has(key)) next.delete(key); else next.add(key);
        setHidden(next);
        setFailure('');
        if (owner) save({room:key,hidden:next.has(key)});
    }
    return {hidden, loaded, failure, sync, toggle};
}
