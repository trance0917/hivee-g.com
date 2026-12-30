// メモは地形・抽選枠・現在の品目に紐づけ、実際の差し替え後には旧案を表示しない。
const storageKey = 'hivee.settings.terrain-drops.ideas.v1';
const field = <T extends HTMLElement = HTMLElement>(id: string) => document.getElementById(id) as T;
const query = field<HTMLInputElement>('query');
const group = field<HTMLSelectElement>('group');
const grade = field<HTMLSelectElement>('grade');
const status = field<HTMLSelectElement>('status');
const compact = field<HTMLInputElement>('compact');
const review = field<HTMLButtonElement>('review');
const detail = field<HTMLDialogElement>('detail');
const replacement = field<HTMLInputElement>('replacement');
const proposals = field<HTMLDialogElement>('proposals');
const list = field<HTMLTextAreaElement>('list');
const normalize = (text: string) => text.normalize('NFKC').toLowerCase().trim();

const rows = Array.from(document.querySelectorAll<HTMLTableRowElement>('tbody tr[data-terrain]'), row => {
    const terrain = row.dataset.terrain!;
    const cells = Array.from(row.querySelectorAll('td'), cell => {
        const {group, grade, label, code, id, name} = cell.dataset;
        const key = JSON.stringify([row.dataset.code, group, grade, id, code, name]);
        const search = normalize([terrain, row.dataset.code, name, code].join(' '));
        const image = cell.querySelector('img');
        const slot = {cell, key, search, image, title: terrain + '　' + label, name: name || '未設定'};
        cell.querySelector('button')!.addEventListener('click', () => openDetail(slot));
        return slot;
    });
    return {row, cells};
});
const slots = rows.flatMap(row => row.cells);
type Slot = typeof slots[number];
let current: Slot;
const ideas = new Map<string, string>();

// ブラウザの保存が利用できない場合も、画面を閉じるまでは候補を比較・コピーできる。
try {
    const data: unknown = JSON.parse(localStorage.getItem(storageKey) ?? '{}');
    if (data && typeof data === 'object') {
        for (const [key, value] of Object.entries(data)) {
            if (typeof value === 'string' && value.length <= replacement.maxLength) ideas.set(key, value);
        }
    }
} catch {
    field('storage-warning').hidden = false;
}

function updateIdea(value: string | null) {
    if (value === null) ideas.delete(current.key);
    else ideas.set(current.key, value);
    try {
        localStorage.setItem(storageKey, JSON.stringify(Object.fromEntries(ideas)));
    } catch {
        field('storage-warning').hidden = false;
    }
    detail.close();
    render();
}

function openDetail(slot: Slot) {
    current = slot;
    const {id, weight, code, description} = slot.cell.dataset;
    field('slot-label').textContent = slot.title;
    field('item-name').textContent = slot.name;
    field('item-info').textContent = id ? '#' + id + ' ・ ' + code + ' ・ 重量 ' + weight : '';
    field('description').textContent = description || (id ? '説明は未登録です。' : 'この枠には品目がありません。');
    field('art').replaceChildren();
    if (slot.image) {
        const image = new Image();
        image.src = slot.image.src;
        image.alt = '';
        field('art').append(image);
    }
    replacement.value = ideas.get(slot.key) ?? '';
    field('remove').hidden = !ideas.has(slot.key);
    field('save').textContent = ideas.has(slot.key) ? '候補を更新' : '候補に追加';
    detail.showModal();
}

function render() {
    // 別の枠へ移すだけの品は、移動元の変更も反映した最終案で判定する。空欄の案は現状維持。
    const plannedName = (slot: Slot) => normalize(ideas.get(slot.key) || slot.cell.dataset.name || '');
    const names = new Map<string, Slot[]>();
    for (const slot of slots) {
        const name = plannedName(slot);
        if (!name) continue;
        if (!names.has(name)) names.set(name, []);
        names.get(name)!.push(slot);
    }
    const conflicts = Array.from(names.values()).filter(entries => entries.length > 1);
    const warning = conflicts.map(entries => {
        const first = entries[0];
        return '「' + (ideas.get(first.key) || first.name) + '」' + entries.map(slot => slot.title).join('、');
    }).join(' ／ ');
    for (const id of ['conflicts', 'review-conflicts']) {
        field(id).hidden = !warning;
        field(id).textContent = warning ? '差し替え後に品名が重複します。' + warning : '';
    }

    // 系統・レア度は列ごと絞る。検索中は同じ地形の他の品も薄く残し、横並びで比較できる。
    const words = normalize(query.value).split(/\s+/).filter(Boolean);
    const filtering = words.length > 0 || !!status.value;
    const showColumn = (cell: HTMLElement) => (!group.value || group.value === cell.dataset.group)
        && (!grade.value || grade.value === cell.dataset.grade);
    const headings = Array.from(document.querySelectorAll<HTMLTableCellElement>('thead th[data-grade]'));
    for (const th of headings) th.hidden = !showColumn(th);
    for (const th of document.querySelectorAll<HTMLTableCellElement>('thead th[scope=colgroup]')) {
        const span = headings.filter(h => !h.hidden && h.dataset.group === th.dataset.group).length;
        th.hidden = !span;
        th.colSpan = span || 1;
    }
    document.body.classList.toggle('compact', compact.checked);
    document.body.style.setProperty('--columns', grade.value || group.value === '0' ? '1' : '3');

    let terrains = 0, matches = 0, count = 0;
    for (const {row, cells} of rows) {
        let visible = false;
        for (const slot of cells) {
            const {cell, image, search, key} = slot;
            const idea = ideas.get(key);
            const duplicate = (names.get(plannedName(slot))?.length ?? 0) > 1;
            cell.querySelector<HTMLElement>('.duplicate')!.hidden = !duplicate;
            const marked = idea !== undefined;
            if (marked) count++;
            const text = cell.querySelector<HTMLElement>('.idea')!;
            text.hidden = !marked;
            text.textContent = marked ? '→ ' + (idea || '未定') : '';
            cell.classList.toggle('marked', marked);
            cell.hidden = !showColumn(cell);
            const stateMatches = !status.value || (status.value === 'marked' ? marked
                : status.value === 'duplicate' ? duplicate
                : status.value === 'empty' ? !cell.dataset.id : !!cell.dataset.id && !image);
            const match = !cell.hidden && stateMatches
                && words.every(word => search.includes(word) || normalize(idea ?? '').includes(word));
            cell.classList.toggle('match', filtering && match);
            cell.classList.toggle('other', filtering && !match);
            if (match) {
                matches++;
                visible = true;
            }
        }
        row.hidden = !visible;
        if (visible) terrains++;
    }
    field('results').textContent = terrains + ' / ' + rows.length + ' 地形　' + matches + ' / ' + slots.length + ' 枠';
    field('count').textContent = String(count);
    field('no-results').hidden = matches > 0;
    review.disabled = count === 0;
}

if (rows.length) {
    // 共通はエピックのみ。矛盾する条件が残った場合は直前に選んだ方を優先する。
    for (const control of [query, group, grade, status, compact]) {
        control.addEventListener('input', () => {
            if (group.value && grade.value && (group.value === '0') !== (grade.value === 'epic')) {
                if (control === group) grade.value = '';
                else group.value = '';
            }
            render();
        });
    }
    field('reset').addEventListener('click', () => {
        query.value = group.value = grade.value = status.value = '';
        render();
    });
    detail.querySelector('form')!.addEventListener('submit', event => {
        event.preventDefault();
        updateIdea(replacement.value.trim());
    });
    field('remove').addEventListener('click', () => updateIdea(null));
    for (const button of document.querySelectorAll<HTMLButtonElement>('[data-close]')) {
        button.addEventListener('click', () => button.closest('dialog')!.close());
    }
    // 一覧はフィルタ条件に依存させず、地形の表示順に揃えてそのまま共有できる形にする。
    review.addEventListener('click', () => {
        list.value = slots.filter(slot => ideas.has(slot.key)).map(slot =>
            slot.title + '　' + slot.name + ' → ' + (ideas.get(slot.key) || '未定')).join('\n');
        field('copy-result').textContent = '';
        proposals.showModal();
    });
    field('copy').addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(list.value);
            field('copy-result').textContent = '候補一覧をコピーしました。';
        } catch {
            list.focus();
            list.select();
            field('copy-result').textContent = '選択したテキストを手動でコピーしてください。';
        }
    });
    render();
}

export {};
