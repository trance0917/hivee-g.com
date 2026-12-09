import type { MapCharacter } from './mapCharacters';
import { activityLabels } from './mapCharacters';
import { travelDuration } from '../components/panels/travelDuration';

export type FairyHit = { fairy: MapCharacter; x: number; top: number; bottom: number; radius: number };

/** 座標は地図キャンバス内のCSSピクセル。重なった妖精は同じ吹き出しにまとめる。 */
export function createFairyActivityPopup(container: HTMLElement) {
    let selected: number[] = [];
    let element: HTMLDivElement | null = null;
    let lastText = '';
    function close() {
        element?.remove();
        element = null;
        selected = [];
        lastText = '';
    }
    function show(ids: number[]) {
        close();
        selected = ids;
        element = document.createElement('div');
        element.className = 'pointer-events-none absolute left-0 top-0 z-[1] max-w-full whitespace-pre-line rounded border border-[#c6a570] bg-[#fffaf0]/95 px-2 py-1 text-xs font-semibold text-[#4e3924] shadow';
        element.setAttribute('role', 'note');
        container.append(element);
        element.hidden = true;
    }
    function refresh(hits: FairyHit[], now: number) {
        if (!element) return;
        const rows = hits.filter(hit => selected.includes(hit.fairy.id) && hit.fairy.activity);
        element.hidden = !rows.length;
        if (!rows.length) return;
        const text = rows.map(({fairy}) => {
            const activity = fairy.activity!;
            const seconds = Math.max(0, Math.ceil((activity.until - now) / 1000));
            if (activity.phase === 'waiting') return fairy.name + '　' + seconds + '秒後に出発';
            return fairy.name + '　' + activityLabels[activity.phase] + ' ' + travelDuration(seconds);
        }).join('\n');
        if (text !== lastText) { element.textContent = text; lastText = text; }
        const anchor = rows[0];
        const x = Math.max(4, Math.min(container.clientWidth - element.offsetWidth - 4, anchor.x - element.offsetWidth / 2));
        const y = anchor.top > element.offsetHeight + 8 ? anchor.top - element.offsetHeight - 5 : anchor.bottom + 5;
        element.style.transform = 'translate(' + Math.round(x) + 'px,' + Math.round(y) + 'px)';
    }
    return {
        refresh, close, show,
        inspect(x: number, y: number, hits: FairyHit[], now: number) {
            const ids = hits.filter(h => h.fairy.activity && Math.abs(x - h.x) <= h.radius && y >= h.top && y <= h.bottom).map(h => h.fairy.id);
            const same = ids.length === selected.length && ids.every(id => selected.includes(id));
            close();
            if (!ids.length || same) return ids.length > 0;
            show(ids);
            refresh(hits, now);
            return true;
        },
    };
}
