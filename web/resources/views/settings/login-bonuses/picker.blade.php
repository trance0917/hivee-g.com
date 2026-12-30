{{-- 保存フォームから独立させ、キャンセル時は個数と候補をそのまま残す。 --}}
<dialog id="item-picker" aria-labelledby="picker-title">
    <div class="picker-shell">
        <header class="picker-heading">
            <h2 id="picker-title">報酬アイテムを選ぶ</h2>
            <span class="sub picker-hint">画像にマウスを乗せて詳細を確認。クリックで選択・解除できます。</span>
            <span class="sub touch-hint">タップで詳細を表示して選択・解除</span>
            <button id="close-picker" type="button" aria-label="選択を取り消して閉じる">×</button>
        </header>
        <div class="filters">
            <div class="search-row">
                <input id="item-search" type="search" aria-label="アイテムを検索" placeholder="アイテム名・効果・地形・コードで検索" autocomplete="off">
                <span id="match-count" role="status"></span>
            </div>
            <div id="categories" class="chips" role="group" aria-label="カテゴリ"></div>
            <div id="rarities" class="chips" role="group" aria-label="レアリティ"></div>
        </div>
        <div class="catalog">
            <div id="item-grid" role="group" aria-label="アイテム一覧"></div>
            <aside id="item-detail" aria-label="アイテムの詳細" aria-live="polite" tabindex="0"></aside>
        </div>
        <footer class="picker-footer">
            <div class="selection">
                <strong id="pick-counter" role="status"></strong>
                <div id="picked" role="group" aria-label="選択中のアイテムを押すと外れます"></div>
            </div>
            <div class="picker-actions">
                <button type="button" id="cancel-items" class="secondary">キャンセル</button>
                <button type="button" id="apply-items" class="primary">候補に反映</button>
            </div>
        </footer>
    </div>
</dialog>
<aside id="item-tip" role="tooltip" hidden></aside>

<script>
(() => {
    // 登録済みの報酬とモーダルで同じマスタを使い、説明文は常にテキストとして表示する。
    const items = {{ Illuminate\Support\Js::from($items) }};
    const initial = {{ Illuminate\Support\Js::from(array_values((array) old('items', $current->all()))) }};
    const maxChoices = {{ $maxChoices }};
    const byId = new Map(items.map(item => [Number(item.id), item]));
    const grades = { normal: 'ノーマル', rare: 'レア', super_rare: 'スーパーレア', epic: 'エピック' };
    const get = id => document.getElementById(id);
    const dialog = get('item-picker');
    const grid = get('item-grid');
    const detail = get('item-detail');
    const search = get('item-search');
    const tip = get('item-tip');
    let rewards = new Map();
    let draft = new Set();

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text != null) node.textContent = text;
        return node;
    }

    function button(className, label) {
        const node = el('button', className);
        node.type = 'button';
        node.setAttribute('aria-label', label);
        return node;
    }

    function picture(item) {
        const frame = el('span', 'picture');
        frame.dataset.grade = item.rarity;
        const img = el('img');
        img.alt = '';
        img.loading = 'lazy';
        img.src = item.image;
        frame.append(img);
        return frame;
    }

    // 画像の未登録・読込失敗時も、名前と効果で判別・選択できるようにする。
    function missingImage(img) {
        if (img.closest('.picture')) img.parentElement.replaceChildren(el('span', 'missing', '？'));
    }
    document.addEventListener('error', event => {
        if (event.target instanceof HTMLImageElement) missingImage(event.target);
    }, true);
    document.querySelectorAll('.picture img').forEach(img => {
        if (img.complete && !img.naturalWidth) missingImage(img);
    });

    function subtitle(item) {
        const line = el('span', 'meta', item.category_name + ' ・ ' + (grades[item.rarity] ?? item.rarity));
        line.dataset.grade = item.rarity;
        return line;
    }

    function showDetail(panel, item) {
        // 1回のタップでフォーカスとクリックが続いても、同じ内容を読み上げ直さない。
        if (panel.dataset.item === String(item.id)) return;
        panel.dataset.item = String(item.id);
        const heading = el('div', 'detail-heading');
        const title = el('div');
        title.append(el('strong', '', item.name), subtitle(item));
        heading.append(picture(item), title);
        panel.replaceChildren(heading);
        if (item.effects.length) {
            const list = el('ul', 'effects');
            item.effects.forEach(effect => list.append(el('li', '', effect)));
            panel.append(list);
        }
        if (item.description) panel.append(el('p', 'description', item.description));
        if (!item.effects.length && !item.description) panel.append(el('p', 'sub', '説明・効果は未登録です。'));
        panel.append(el('p', 'item-code', '重量 ' + item.unit_weight + ' ／ ' + item.code));
        panel.scrollTop = 0;
    }

    // 編集欄と登録済み一覧はホバー、キーボードフォーカス、タップのいずれでも詳細を確認できる。
    function bindPeek(node) {
        const item = byId.get(Number(node.dataset.peek));
        if (!item) return;
        const hide = () => { tip.hidden = true; };
        const show = () => {
            if (dialog.open) return;
            showDetail(tip, item);
            tip.hidden = false;
            const rect = node.getBoundingClientRect();
            const left = Math.min(rect.left, window.innerWidth - tip.offsetWidth - 12);
            const top = rect.bottom + 8 + tip.offsetHeight <= window.innerHeight - 8
                ? rect.bottom + 8 : rect.top - tip.offsetHeight - 8;
            tip.style.left = Math.max(12, left) + 'px';
            tip.style.top = Math.max(8, top) + 'px';
        };
        node.setAttribute('aria-describedby', 'item-tip');
        node.addEventListener('mouseenter', show);
        node.addEventListener('focus', show);
        node.addEventListener('click', show);
        node.addEventListener('mouseleave', hide);
        node.addEventListener('blur', hide);
    }
    document.querySelectorAll('[data-peek]').forEach(bindPeek);
    window.addEventListener('scroll', () => { tip.hidden = true; });
    window.addEventListener('resize', () => { tip.hidden = true; });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') tip.hidden = true;
    });
    document.addEventListener('pointerdown', event => {
        if (!event.target.closest('[data-peek]')) tip.hidden = true;
    });

    // 候補を外すと選択数の上限も変わる。旧設定が上限を超えている場合は自動で切り捨てない。
    function renderRewards() {
        const lines = get('reward-lines');
        lines.replaceChildren();
        let index = 0;
        for (const [id, quantity] of rewards) {
            const item = byId.get(id);
            const line = el('div', 'reward-line');
            const info = button('reward-info', item.name + 'の詳細');
            info.dataset.peek = id;
            const title = el('span');
            title.append(el('strong', '', item.name), subtitle(item));
            info.append(picture(item), title);
            bindPeek(info);

            const key = el('input');
            key.type = 'hidden';
            key.name = 'items[' + index + '][item_id]';
            key.value = id;
            const label = el('label', 'quantity');
            const input = el('input');
            input.type = 'number';
            input.min = '1';
            input.max = '65535';
            input.required = true;
            input.name = 'items[' + index + '][quantity]';
            input.value = quantity;
            input.setAttribute('aria-label', item.name + 'の個数');
            input.addEventListener('input', () => rewards.set(id, input.value));
            label.append(input, '個');
            const remove = button('remove-item', item.name + 'を候補から外す');
            remove.textContent = '×';
            remove.addEventListener('click', () => {
                rewards.delete(id);
                renderRewards();
            });
            line.append(info, key, label, remove);
            lines.append(line);
            index++;
        }
        get('candidate-count').textContent = rewards.size;
        get('empty-rewards').hidden = rewards.size !== 0;
        get('too-many').hidden = rewards.size <= maxChoices;
        get('save-reward').disabled = rewards.size === 0 || rewards.size > maxChoices;
        const options = [...document.querySelectorAll('#select-count input')];
        options.forEach(option => { option.disabled = Number(option.value) > rewards.size; });
        if (!options.some(option => option.checked && !option.disabled)) {
            const available = options.filter(option => !option.disabled);
            (available.at(-1) ?? options[0]).checked = true;
        }
    }

    // カナ・全半角の揺れを吸収し、複数の語で効果と品名を併せて検索できるようにする。
    const normalize = value => value.normalize('NFKC').toLowerCase()
        .replace(/[ァ-ヶ]/g, c => String.fromCharCode(c.charCodeAt(0) - 96));
    const filters = { categories: '', rarities: '' };
    const cards = [];
    function chips(id, all, entries) {
        const group = get(id);
        for (const [code, name] of [['', all], ...entries]) {
            const chip = button('chip', name);
            chip.textContent = name;
            chip.setAttribute('aria-pressed', String(!code));
            chip.addEventListener('click', () => {
                filters[id] = code;
                for (const other of group.children) other.setAttribute('aria-pressed', String(other === chip));
                filterCards();
            });
            group.append(chip);
        }
    }

    function filterCards() {
        const terms = normalize(search.value).trim().split(/\s+/);
        let count = 0;
        let first;
        for (const {item, node, keywords} of cards) {
            node.hidden = (filters.categories && filters.categories !== item.category)
                || (filters.rarities && filters.rarities !== item.rarity)
                || !terms.every(term => keywords.includes(term));
            if (!node.hidden) {
                first ??= item;
                count++;
            }
        }
        grid.scrollTop = 0;
        get('match-count').textContent = count + '件';
        get('no-items').hidden = count > 0;
        if (first) showDetail(detail, first);
        else {
            delete detail.dataset.item;
            detail.replaceChildren(el('p', 'sub', '検索語や絞り込みを変えてみてください。'));
        }
    }

    // 同じ品目は再選択できないようにし、外した行の品目はすぐに再利用できるようにする。
    function updateDraft() {
        const full = draft.size >= maxChoices;
        for (const {item, node} of cards) {
            const chosen = draft.has(item.id);
            node.setAttribute('aria-pressed', String(chosen));
            node.setAttribute('aria-disabled', String(full && !chosen));
        }
        get('pick-counter').textContent = '選択中 ' + draft.size + ' / ' + maxChoices + (full ? '（上限）' : '');
        get('apply-items').disabled = draft.size === 0 || draft.size > maxChoices;
        const picked = get('picked');
        picked.replaceChildren();
        for (const id of draft) {
            const item = byId.get(id);
            const node = button('picked-item', item.name + 'を外す');
            node.append(picture(item));
            node.addEventListener('mouseenter', () => showDetail(detail, item));
            node.addEventListener('focus', () => showDetail(detail, item));
            node.addEventListener('click', () => {
                draft.delete(id);
                updateDraft();
            });
            picked.append(node);
        }
    }

    // 一覧の構築は初回オープン時だけ。上限到達後も全品の効果は閲覧できる。
    function buildGrid() {
        // 収穫品の名前順に左右されず、少数の消耗品や装備品へすぐ移れる順で並べる。
        const groups = new Map(items.map(item => [item.category, item.category_name]));
        const order = ['consumable', 'equipment', 'harvest', 'other'];
        const rank = code => order.includes(code) ? order.indexOf(code) : order.length;
        chips('categories', '全カテゴリ', [...groups].sort(([a], [b]) => rank(a) - rank(b)));
        chips('rarities', '全レア度', Object.entries(grades));
        for (const item of items) {
            const node = button('item-card', item.name);
            node.dataset.item = item.id;
            node.append(picture(item), el('span', 'item-name', item.name));
            const inspect = () => showDetail(detail, item);
            node.addEventListener('mouseenter', inspect);
            node.addEventListener('focus', inspect);
            node.addEventListener('click', () => {
                inspect();
                if (draft.has(item.id)) draft.delete(item.id);
                else if (draft.size < maxChoices) draft.add(item.id);
                else return;
                updateDraft();
            });
            grid.append(node);
            const keywords = normalize([item.name, item.code, item.category_name, item.description, ...item.effects].join(' '));
            cards.push({item, node, keywords});
        }
        const empty = el('p', 'sub', '該当するアイテムがありません。');
        empty.id = 'no-items';
        grid.append(empty);
    }

    search.addEventListener('input', filterCards);
    get('add-reward').addEventListener('click', () => {
        tip.hidden = true;
        draft = new Set(rewards.keys());
        if (!get('no-items')) buildGrid();
        search.value = '';
        for (const key of Object.keys(filters)) {
            filters[key] = '';
            const group = get(key);
            for (const chip of group.children) chip.setAttribute('aria-pressed', String(chip === group.firstElementChild));
        }
        updateDraft();
        filterCards();
        dialog.showModal();
    });
    for (const id of ['close-picker', 'cancel-items']) get(id).addEventListener('click', () => dialog.close());
    get('apply-items').addEventListener('click', () => {
        // 残した候補の編集中の個数を引き継ぐ。DBへの保存は「報酬を保存」でのみ行う。
        rewards = new Map([...draft].map(id => [id, rewards.get(id) ?? 1]));
        renderRewards();
        dialog.close();
    });
    for (const row of initial) {
        const id = Number(row?.item_id);
        if (byId.has(id)) rewards.set(id, row.quantity);
    }
    renderRewards();
})();
</script>
