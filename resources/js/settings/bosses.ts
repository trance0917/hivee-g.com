// 村独自ドロップと同じ登録済みマスの地図を使う。
import type { MapCell } from './cellMap';

const picker = document.querySelector<HTMLDialogElement>('#location-picker')!;
const search = picker.querySelector<HTMLFormElement>('#cell-search')!;
const results = picker.querySelector<HTMLElement>('#cell-results')!;
const status = picker.querySelector<HTMLElement>('#cell-status')!;
const confirm = picker.querySelector<HTMLButtonElement>('#confirm-cell')!;
const label = (cell: MapCell) => cell.name ? cell.name + '（' + cell.terrain_name + '）' : cell.terrain_name;
const detail = (cell: MapCell) => cell.hex_id + '　' + Number(cell.latitude).toFixed(5) + ', ' + Number(cell.longitude).toFixed(5);

// 選択中のマスはダイアログの中だけに保持する。閉じる操作では元のフォームを変更しない。
let choice: MapCell | null = null;
let map: ReturnType<typeof import('./cellMap').mountCellMap> | undefined;
let request: AbortController | undefined;
let session = 0;

function choose(cell: MapCell | null) {
    choice = cell;
    picker.querySelector('#cell-choice')!.textContent = cell ? label(cell) : '';
    picker.querySelector('#cell-detail')!.textContent = cell ? detail(cell) : '';
    confirm.disabled = !cell;
    map?.highlight(cell);
}

function clearResults() {
    request?.abort();
    results.hidden = true;
    results.replaceChildren();
}

function dispose() {
    ++session;
    clearResults();
    map?.remove();
    map = undefined;
}

picker.addEventListener('close', () => {
    if (!picker.open) dispose();
});

document.getElementById('editor-body')!.addEventListener('click', async event => {
    const button = (event.target as Element).closest<HTMLButtonElement>('#pick-cell');
    if (!button || picker.open) return;
    dispose();
    const current = session;
    search.reset();
    choose(JSON.parse(button.dataset.cell!));
    status.textContent = '地図を読み込んでいます…';
    picker.showModal();
    try {
        // 一覧・設定の編集だけなら地図ライブラリやタイルは不要。
        const { mountCellMap } = await import('./cellMap');
        if (!picker.open || current !== session) return;
        map = mountCellMap(picker.querySelector('#cell-map')!, choice ?? JSON.parse(button.dataset.center!),
            cell => {
                clearResults();
                choose(cell);
            }, message => { status.textContent = message; });
        map.highlight(choice);
    } catch {
        status.textContent = '地図を表示できません。村名や地形を検索して選択できます。';
    }
});

search.addEventListener('input', clearResults);
search.addEventListener('submit', async event => {
    event.preventDefault();
    clearResults();
    const q = (search.elements.namedItem('q') as HTMLInputElement).value.trim();
    if (!q) return;
    const controller = new AbortController();
    request = controller;
    results.hidden = false;
    results.textContent = '検索中…';
    try {
        const response = await fetch(search.action + '?' + new URLSearchParams({q}), {
            signal:controller.signal, headers:{ Accept:'application/json' },
        });
        if (!response.ok) throw new Error();
        const cells: MapCell[] = await response.json();
        if (controller.signal.aborted) return;
        results.textContent = cells.length ? '' : '一致するマスはありません。';
        for (const cell of cells) {
            const option = document.createElement('button');
            option.type = 'button';
            option.textContent = label(cell) + '　' + detail(cell);
            option.addEventListener('click', () => {
                clearResults();
                choose(cell);
                map?.centerOn(cell);
            });
            results.append(option);
        }
    } catch {
        if (!controller.signal.aborted) results.textContent = '検索できませんでした。もう一度お試しください。';
    }
});

confirm.addEventListener('click', () => {
    if (!choice) return;
    const input = document.querySelector<HTMLInputElement>('#boss-form [name=hex]')!;
    input.value = choice.hex_id;
    input.dispatchEvent(new Event('input', {bubbles:true}));
    const button = document.getElementById('pick-cell')!;
    button.dataset.cell = JSON.stringify(choice);
    document.getElementById('cell-name')!.textContent = label(choice);
    const id = document.getElementById('cell-id')!;
    id.textContent = choice.hex_id;
    id.hidden = false;
    picker.close();
});
