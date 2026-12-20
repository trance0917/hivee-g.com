import axios from 'axios';
import {useEffect, useRef, useState, type RefObject} from 'react';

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
            const bounds = root.getBoundingClientRect();
            const ids: number[] = [];
            for (const row of root.querySelectorAll<HTMLElement>('[data-incoming-dm]')) {
                const id = Number(row.dataset.incomingDm);
                if (acknowledged.current.has(id)) continue;
                const box = row.getBoundingClientRect();
                const top = Math.max(box.top, bounds.top, 0);
                const bottom = Math.min(box.bottom, bounds.bottom, innerHeight);
                if (bottom <= top) continue;
                const hit = document.elementFromPoint(box.left + box.width / 2, (top + bottom) / 2);
                if (hit && row.contains(hit)) ids.push(id);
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
