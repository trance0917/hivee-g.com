import type { MapCell } from './cellMap';

const picker = document.querySelector<HTMLDialogElement>('#village-map-picker')!;
const hex = picker.querySelector<HTMLInputElement>('[name=hex]')!;
const village = picker.querySelector<HTMLElement>('#map-village')!;
const status = picker.querySelector<HTMLElement>('#map-status')!;
const methods = picker.querySelectorAll<HTMLButtonElement>('button[name=source]');
let map: ReturnType<typeof import('./cellMap').mountCellMap> | undefined;
let session = 0;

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
            map = mountCellMap(picker.querySelector('#village-map')!, initial, choose, message => {
                if (current === session) status.textContent = message;
            });
            choose(initial);
        } catch {
            if (current === session) status.textContent = '地図を表示できません。閉じて村の一覧から選択してください。';
        }
    });
}
