import axios from 'axios';
import {useEffect, useRef, useState, type RefObject} from 'react';

// キーボードやダイアログで隠れている行を既読にしない。個人と共同の部屋で同じ可視性を使う。
function visible(root:HTMLElement, row:HTMLElement) {
    const bounds = root.getBoundingClientRect();
    const box = row.getBoundingClientRect();
    const top = Math.max(box.top, bounds.top, window.visualViewport?.offsetTop ?? 0);
    const bottom = Math.min(box.bottom, bounds.bottom, window.visualViewport
        ? window.visualViewport.offsetTop + window.visualViewport.height : innerHeight);
    if (bottom <= top) return false;
    const hit = document.elementFromPoint(box.left + box.width / 2, (top + bottom) / 2);
    return !!hit && row.contains(hit);
}

/** 村・交流・討伐は開いた部屋の、実際に見えた他者の最終発言までを既読にする。 */
export function useRoomReads(log:RefObject<HTMLDivElement|null>, owner:number|undefined, room:string|undefined, fromServer:number) {
    const [read,setRead] = useState<Record<string,number>>({});
    const last = room ? Math.max(fromServer,read[room] ?? 0) : 0;
    useEffect(()=>{
        const root = log.current;
        if (!owner || !room || !root) return;
        const signal = new AbortController();
        let busy = false;
        let timer:number;
        const check = async()=>{
            if (busy || document.hidden || !document.hasFocus()) return;
            let latest = last;
            for (const row of root.querySelectorAll<HTMLElement>('[data-room-post]')) {
                const id = Number(row.dataset.roomPost);
                if (id > latest && visible(root,row)) latest = id;
            }
            if (latest <= last) return;
            busy = true;
            try {
                const {data} = await axios.put<{message_id:number}>('/api/chat/rooms/read',{room,message_id:latest},
                    {loadingScope:false, signal:signal.signal, headers:{'X-World-User-Id':String(owner)}});
                if (!signal.signal.aborted) setRead(old=>({...old,[room]:Math.max(old[room] ?? 0,data.message_id)}));
            } catch {
                if (!signal.signal.aborted) timer=window.setTimeout(check,10000);
            } finally { busy=false; }
        };
        // 発言の連続到着やスクロールで一行ごとに通信しない。
        const schedule = ()=>{ window.clearTimeout(timer); timer=window.setTimeout(check,250); };
        const observer = new MutationObserver(schedule);
        observer.observe(root,{childList:true,subtree:true});
        schedule();
        root.addEventListener('scroll',schedule);
        window.addEventListener('focus',schedule);
        document.addEventListener('visibilitychange',schedule);
        window.visualViewport?.addEventListener('resize',schedule);
        return ()=>{
            signal.abort();
            window.clearTimeout(timer);
            observer.disconnect();
            root.removeEventListener('scroll',schedule);
            window.removeEventListener('focus',schedule);
            document.removeEventListener('visibilitychange',schedule);
            window.visualViewport?.removeEventListener('resize',schedule);
        };
    },[log,owner,room,last]);
    return read;
}

/** 表示中の受信行だけをまとめて既読にする。フィルター、他のモーダル、非表示タブも考慮する。 */
export function useReadDirectMessages(log: RefObject<HTMLDivElement | null>, enabled: boolean) {
    const acknowledged = useRef(new Set<number>());
    const [readIds, setReadIds] = useState<ReadonlySet<number>>(() => new Set());
    useEffect(() => {
        const root = log.current;
        if (!enabled || !root) return;
        const controller = new AbortController();
        let sending = false;
        async function check() {
            if (!root || sending || document.visibilityState !== 'visible' || !document.hasFocus()) return;
            const ids: number[] = [];
            for (const row of root.querySelectorAll<HTMLElement>('[data-incoming-dm]')) {
                const id = Number(row.dataset.incomingDm);
                if (acknowledged.current.has(id)) continue;
                if (visible(root,row)) ids.push(id);
            }
            if (!ids.length) return;
            sending = true;
            try {
                await axios.put('/api/chat/messages/read', {ids}, {loadingScope:false, signal:controller.signal});
                // 通信失敗時は未読のまま残す。実際に見えていてサーバーに反映した分だけ除く。
                for (const id of ids) acknowledged.current.add(id);
                while (acknowledged.current.size > 500) acknowledged.current.delete(acknowledged.current.values().next().value!);
                setReadIds(new Set(acknowledged.current));
            } catch { /* 表示が続いていれば次の確認で再送する。 */ }
            finally { sending = false; }
        }
        void check();
        const changes = new MutationObserver(check);
        changes.observe(root, {childList:true, subtree:true});
        const timer = window.setInterval(check, 5000);
        window.addEventListener('focus', check);
        root.addEventListener('scrollend', check);
        return () => {
            controller.abort();
            changes.disconnect();
            clearInterval(timer);
            window.removeEventListener('focus', check);
            root.removeEventListener('scrollend', check);
        };
    }, [enabled, log]);
    return readIds;
}
