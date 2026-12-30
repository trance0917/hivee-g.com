import type { MapCell } from './cellMap';

const picker = document.querySelector<HTMLDialogElement>('#village-map-picker')!;
const hex = picker.querySelector<HTMLInputElement>('[name=hex]')!;
const village = picker.querySelector<HTMLElement>('#map-village')!;
const status = picker.querySelector<HTMLElement>('#map-status')!;
const methods = picker.querySelectorAll<HTMLButtonElement>('button[name=source]');
let map: ReturnType<typeof import('./cellMap').mountCellMap> | undefined;
let session = 0;

// 宝箱の候補は地図の表示範囲外に移動しても保持し、登録するまではサーバーへ送信しない。
const chestList = document.querySelector<HTMLElement>('#treasure-cells');
const candidates = chestList ? new Set(Array.from(chestList.querySelectorAll('input'), input => input.value)) : undefined;
function paintCandidates() {
    if (!chestList || !candidates) return;
    chestList.replaceChildren();
    const count = '候補 '+candidates.size+' マス';
    picker.querySelector('#selected-count')!.textContent = count;
    document.querySelector('#candidate-count')!.textContent = count;
    for (const id of candidates) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'cells[]';
        input.value = id;
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.textContent = id+' ×';
        remove.addEventListener('click', () => { candidates.delete(id); paintCandidates(); });
        chestList.append(input, remove);
    }
}
paintCandidates();

function choose(cell: MapCell | null) {
    // 地図と送信先を同時に更新し、未登録マスを押した後に直前の村へ進ませない。
    hex.value = cell?.hex_id ?? '';
    const label = cell?.name && cell.name !== cell.terrain_name ? cell.name + '（' + cell.terrain_name + '）' : cell?.terrain_name;
    village.textContent = cell ? label + '　' + cell.hex_id : '';
    methods.forEach(button => { button.disabled = !cell; });
    map?.highlight(cell);
}

function dispose() {
    ++session;
    map?.remove();
    map = undefined;
}

picker.querySelector('[data-close-map]')!.addEventListener('click', () => picker.close());
picker.addEventListener('close', () => { if (!picker.open) dispose(); });

for (const button of document.querySelectorAll<HTMLButtonElement>('[data-village-map]')) {
    button.addEventListener('click', async () => {
        if (picker.open) return;
        dispose();
        const current = session;
        choose(null);
        status.textContent = '地図を読み込んでいます…';
        picker.showModal();
        try {
            // 検索一覧だけで編集する場合は地図を読み込まない。閉じて別の村を開いた場合も古い応答を捨てる。
            const { cellFromHex, mountCellMap } = await import('./cellMap');
            if (!picker.open || current !== session) return;
            const { hex: id, name, terrain } = button.dataset;
            const initial = id && terrain ? cellFromHex({ hex_id: id, name, terrain_name: terrain }) : null;
            // 編集時は選択中の候補付近から始め、地図を開き直しても選択を変えない。
            const first = candidates?.values().next().value;
            const center = first ? cellFromHex({hex_id: first, terrain_name: ''}) : initial;
            map = mountCellMap(picker.querySelector('#village-map')!, center, cell => {
                if (candidates && cell) {
                    if (!candidates.delete(cell.hex_id)) candidates.add(cell.hex_id);
                    paintCandidates();
                }
                choose(cell);
            }, message => {
                if (current === session) status.textContent = message;
            }, candidates);
            choose(initial);
        } catch {
            if (current === session) status.textContent = candidates
                ? '地図を表示できません。接続を確認し、地図を開き直してください。'
                : '地図を表示できません。閉じて村の一覧から選択してください。';
        }
    });
}
