{{-- 確率・残数は編集フォームだけに保持し、選択モーダルのキャンセルで変更しない。 --}}
<template id="placement">
    <div class="placement">
        <div class="identity">
            <img width="46" height="46" alt="" loading="lazy">
            <div><strong></strong><small></small></div>
            <input type="hidden" data-key="item_id">
            <input type="hidden" data-key="rarity">
        </div>
        <label>重み<input type="number" data-key="weight" min="1" max="4294967295" step="1" required></label>
        <label>残数<input type="number" data-key="remaining_quantity" step="1" required></label>
        <span>配置数<strong class="quantity"></strong></span>
        <span>当選率<strong class="chance"></strong></span>
        <button class="remove" type="button">外す</button>
    </div>
</template>
<dialog id="item-picker" aria-labelledby="picker-heading">
    <div class="picker-shell">
        <div class="heading">
            <h2 id="picker-heading"></h2>
            <button type="button" id="close-picker" aria-label="閉じる">×</button>
        </div>
        <div class="search">
            <input id="item-search" type="search" placeholder="名前・説明・コードで検索" aria-label="品目を検索" autofocus>
            <span id="matches" role="status"></span>
        </div>
        <div id="categories" role="group" aria-label="カテゴリ"></div>
        <div id="choices">
            <p class="note" hidden id="no-items">該当する品目がありません。</p>
        </div>
        <div class="preview" id="preview" aria-live="polite"></div>
        <div class="picker-actions">
            <button type="button" id="cancel-items">キャンセル</button>
            <button type="button" id="add-items" class="add" disabled>選んだ品目を追加</button>
        </div>
    </div>
</dialog>
<script>
(() => {
    // 画面を開いた時点の在庫に対して編集し、実際の競合判定と抽選はサーバーで行う。
    const catalog = {{ Illuminate\Support\Js::from($items) }};
    const stock = {{ Illuminate\Support\Js::from($stock) }};
    const labels = { normal: 'ノーマル', rare: 'レア' };
    const byId = new Map(catalog.map(item => [Number(item.id), item]));
    const get = id => document.getElementById(id);
    const form = get('drop-form');
    const picker = get('item-picker');
    const search = get('item-search');
    const choices = get('choices');
    const rows = { normal: new Map(), rare: new Map() };
    const percent = bps => (bps / 100).toFixed(2) + '%';
    let dirty = false;

    // 当選率は枠の確率に在庫のある各品目の重み比率を掛ける。品切れ枠は全てはずれに含む。
    function update() {
        let total = 0, hit = 0, index = 0, missing = false;
        for (const grade of Object.keys(rows)) {
            const rate = Math.round(get(grade + '-rate').valueAsNumber * 100);
            total += rate;
            const available = [];
            const start = index;
            let sum = 0;
            for (const line of rows[grade].values()) {
                if (line.removed) continue;
                for (const input of line.node.querySelectorAll('[data-key]')) {
                    input.name = 'items[' + index + '][' + input.dataset.key + ']';
                }
                index++;
                const count = line.remaining.valueAsNumber;
                const weight = line.weight.valueAsNumber;
                const placed = Math.max(line.initial, line.initial - line.before + count);
                line.quantity.textContent = Number.isFinite(placed) ? placed.toLocaleString('ja-JP') : '—';
                line.chance.textContent = '0.00%';
                if (count > 0 && weight > 0) {
                    sum += weight;
                    available.push(line);
                }
            }
            if (sum > 0) hit += rate;
            for (const line of available) {
                const chance = rate * line.weight.valueAsNumber / sum;
                line.chance.textContent = !Number.isFinite(chance) ? '—' : chance > 0 && chance < 1 ? '0.01%未満' : percent(chance);
            }
            const empty = get(grade + '-empty');
            empty.hidden = sum > 0;
            // 既存の品切れは有効。配置自体を外した場合は率も0に戻してから保存する。
            const needsItem = index === start && rate > 0;
            if (needsItem) missing = true;
            empty.classList.toggle('error', needsItem);
            empty.textContent = needsItem ? '品目を追加するか、当選率を0％にしてください。'
                : rate > 0 ? '在庫がないため、この枠ははずれになります。' : '在庫のある品目がありません。';
        }
        const invalid = total > 10000;
        get('total').textContent = Number.isFinite(total) ? percent(total) : '—';
        get('hit').textContent = !invalid && Number.isFinite(total) ? percent(hit) : '—';
        get('miss').textContent = !invalid && Number.isFinite(total) ? percent(10000 - hit) : '—';
        get('rate-error').hidden = !invalid;
        get('save-drops').disabled = invalid || missing;
    }

    function thumbnail(img, item) {
        img.addEventListener('error', () => { img.src = '/assets/images/items/shared/village-unique.svg'; }, { once: true });
        img.src = item.image;
    }

    function addLine(data, existing) {
        const id = Number(data.item_id);
        const grade = data.rarity;
        const item = byId.get(id);
        const node = get('placement').content.firstElementChild.cloneNode(true);
        const field = key => node.querySelector('[data-key="' + key + '"]');
        const weight = field('weight');
        const remaining = field('remaining_quantity');
        const name = labels[grade] + 'の' + item.name;
        node.querySelector('strong').textContent = item.name;
        node.querySelector('small').textContent = item.category_name + ' ／ ' + item.code;
        thumbnail(node.querySelector('img'), item);
        for (const input of node.querySelectorAll('[data-key]')) input.value = data[input.dataset.key];
        weight.setAttribute('aria-label', name + 'の重み');
        remaining.setAttribute('aria-label', name + 'の残数');
        const initial = Number(data.initial_quantity ?? 0);
        const before = existing ? Number(data.remaining_quantity) : 0;
        remaining.min = existing ? 0 : 1;
        remaining.max = 4294967295 - (initial - before);
        const line = {
            node, weight, remaining, initial, before, removed: false,
            chance: node.querySelector('.chance'), quantity: node.querySelector('.quantity'),
        };
        const remove = node.querySelector('.remove');
        remove.setAttribute('aria-label', name + 'を外す');
        remove.addEventListener('click', () => {
            // 保存前なら取り消せるように既存の行を残す。送信対象からは外す。
            if (existing) {
                line.removed = !line.removed;
                node.classList.toggle('removed', line.removed);
                for (const input of node.querySelectorAll('input')) input.disabled = line.removed;
                remove.textContent = line.removed ? '戻す' : '外す';
                remove.setAttribute('aria-label', name + 'を' + remove.textContent);
            } else {
                rows[grade].delete(id);
                node.remove();
            }
            dirty = true;
            update();
        });
        rows[grade].set(id, line);
        get(grade + '-rows').append(node);
    }

    // 同じ品目を異なる枠に配置できるため、選択済みかどうかは開いた枠の中だけで判定する。
    const draft = new Set();
    const cards = [];
    let target;
    let filter = '';
    const normalize = text => text.normalize('NFKC').toLowerCase()
        .replace(/[ァ-ヶ]/g, c => String.fromCharCode(c.charCodeAt(0) - 96));
    function filterCards() {
        const words = normalize(search.value).trim().split(/\s+/);
        let count = 0;
        for (const {card, item, terms} of cards) {
            card.hidden = (filter !== '' && item.category_name !== filter) || !words.every(word => terms.includes(word));
            if (!card.hidden) count++;
        }
        get('matches').textContent = count + '件';
        get('no-items').hidden = count > 0;
        get('preview').textContent = '画像を選ぶと説明が表示されます。複数の品目をまとめて追加できます。';
        choices.scrollTop = 0;
    }

    function countSelection() {
        get('add-items').disabled = draft.size === 0;
        get('add-items').textContent = draft.size > 0 ? draft.size + '品を追加' : '選んだ品目を追加';
    }

    function buildPicker() {
        for (const category of new Set(['', ...catalog.map(item => item.category_name)])) {
            const chip = document.createElement('button');
            chip.type = 'button';
            chip.textContent = category || 'すべて';
            chip.addEventListener('click', () => {
                filter = category;
                for (const other of get('categories').children) other.setAttribute('aria-pressed', String(other === chip));
                filterCards();
            });
            get('categories').append(chip);
        }
        for (const item of catalog) {
            const id = Number(item.id);
            const card = document.createElement('button');
            card.type = 'button';
            card.dataset.item = id;
            const image = document.createElement('img');
            image.loading = 'lazy';
            image.alt = '';
            thumbnail(image, item);
            card.append(image, item.name);
            const preview = () => {
                get('preview').textContent = [item.name, item.code, item.description].filter(Boolean).join('　');
            };
            card.addEventListener('mouseenter', preview);
            card.addEventListener('focus', preview);
            card.addEventListener('click', () => {
                preview();
                if (draft.has(id)) draft.delete(id);
                else draft.add(id);
                card.setAttribute('aria-pressed', String(draft.has(id)));
                countSelection();
            });
            choices.append(card);
            cards.push({ id, item, card, terms: normalize([item.name, item.code, item.description, item.category_name].join(' ')) });
        }
    }
    for (const button of document.querySelectorAll('[data-add]')) {
        button.addEventListener('click', () => {
            target = button.dataset.add;
            if (!get('categories').firstElementChild) buildPicker();
            get('picker-heading').textContent = labels[target] + 'に品目を追加';
            for (const {card, id} of cards) {
                card.disabled = rows[target].has(id);
                card.setAttribute('aria-pressed', 'false');
            }
            draft.clear();
            countSelection();
            search.value = '';
            get('categories').firstElementChild.click();
            picker.showModal();
        });
    }
    search.addEventListener('input', filterCards);
    get('add-items').addEventListener('click', () => {
        for (const id of draft) addLine({ item_id: id, rarity: target, weight: 1, remaining_quantity: 1 }, false);
        dirty = true;
        update();
        picker.close();
    });
    for (const id of ['close-picker', 'cancel-items']) get(id).addEventListener('click', () => picker.close());

    // 村や収穫方法を切り替えたときに、編集中の変更が黙って消えないようにする。
    form.addEventListener('input', () => { dirty = true; update(); });
    window.addEventListener('beforeunload', event => {
        if (dirty) { event.preventDefault(); event.returnValue = true; }
    });
    form.addEventListener('submit', () => {
        // ブラウザが数値として受理する「.5」「1e2」も、検証済みの値を通常の十進表記に揃えて送る。
        for (const grade of Object.keys(rows)) {
            const rate = get(grade + '-rate');
            rate.value = rate.valueAsNumber.toFixed(2);
        }
        for (const field of form.querySelectorAll('input[type="number"][data-key]')) {
            if (!field.disabled) field.value = String(field.valueAsNumber);
        }
        dirty = false;
    });
    for (const line of stock) addLine(line, true);
    update();
    get('items-complete').disabled = false;
})();
</script>
