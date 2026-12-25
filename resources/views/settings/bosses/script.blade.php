<script>
(() => {
    const editor = document.getElementById('editor');
    const body = document.getElementById('editor-body');
    const notice = document.getElementById('notice');
    const naming = document.getElementById('naming');
    const templateForm = document.getElementById('template-form');
    const saveAs = document.getElementById('save-as');
    const add = document.querySelector('[data-add]');
    let saving = false;
    let loading = null;

    function showNotice(text = '', error = false) {
        notice.textContent = text;
        notice.hidden = !text;
        notice.classList.toggle('error', error);
    }

    function setBusy() {
        body.inert = saving || !!loading;
        body.setAttribute('aria-busy', String(body.inert));
        editor.querySelectorAll('footer button').forEach(button => {
            button.disabled = body.inert || !body.querySelector('#boss-form');
        });
        document.querySelectorAll('#editor .close, #naming button').forEach(button => {
            button.disabled = saving;
        });
    }

    // 見た目の合計もサーバーと同様、0.1%を1とする整数で合算する。
    function totals() {
        body.querySelectorAll('[data-total]').forEach(output => {
            const fields = body.querySelectorAll('[data-pool="' + output.dataset.total + '"]');
            const total = Array.from(fields).reduce((sum, input) => sum + Math.round(Number(input.value) * 10), 0);
            output.value = total / 10 + '%';
            output.classList.toggle('invalid', total !== 1000);
        });
    }

    // 2表の選択状態は独立。追加候補は開いたときだけ作り、同じ等級から続けて選べるようにする。
    function setupDrops(section, items) {
        const rows = section.querySelector('tbody');
        // 登録済みの表には必ず1行以上ある。全行を外しても追加できるよう初期行を控える。
        const sample = rows.rows[0].cloneNode(true);
        const picker = section.querySelector('details');
        const search = picker.querySelector('input');
        const grade = picker.querySelector('select');
        const options = picker.querySelector('.drop-options');
        const status = picker.querySelector('[role=status]');
        const selected = new Set(Array.from(rows.querySelectorAll('[type=hidden]'), field => field.value));

        function update() {
            Array.from(rows.rows).forEach((row, i) => {
                row.querySelectorAll('[data-pool]').forEach(field => {
                    field.name = 'rates[' + field.dataset.pool + '][' + i + ']';
                });
            });
            section.querySelector('[data-empty]').hidden = rows.rows.length > 0;
            showNotice();
            totals();
        }

        function filter() {
            const query = search.value.trim().toLowerCase();
            let count = 0;
            for (const button of options.children) {
                button.hidden = (grade.value && button.dataset.grade !== grade.value) || !button.dataset.search.includes(query);
                if (!button.hidden && !button.disabled) count++;
            }
            status.textContent = count ? '追加できる品目 ' + count + '件' : '追加できる品目がありません。';
        }

        picker.addEventListener('toggle', () => {
            if (!picker.open) return;
            if (!options.children.length) {
                const labels = new Map(Array.from(grade.options, option => [option.value, option.text]));
                for (const item of items) {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'portrait';
                    button.dataset.id = item.id;
                    button.dataset.grade = item.rarity;
                    button.dataset.search = (item.name + ' ' + item.code).toLowerCase();
                    button.disabled = selected.has(String(item.id));
                    const portrait = sample.querySelector('.portrait').cloneNode(true);
                    const img = portrait.querySelector('img');
                    // 未制作の画像には複製元の絵を残さず、品名と等級で選べるようにする。
                    img.hidden = !item.image;
                    img.loading = 'lazy';
                    if (item.image) img.src = item.image;
                    else img.removeAttribute('src');
                    portrait.querySelector('span').textContent = item.name;
                    portrait.querySelector('small').textContent = labels.get(item.rarity);
                    button.append(...portrait.childNodes);
                    options.append(button);
                }
            }
            filter();
            search.focus({preventScroll:true});
        });
        search.addEventListener('input', filter);
        search.addEventListener('keydown', event => { if (event.key === 'Enter') event.preventDefault(); });
        grade.addEventListener('change', filter);
        options.addEventListener('click', event => {
            const button = event.target.closest('button');
            if (!button || button.disabled) return;
            const id = button.dataset.id;
            const name = button.querySelector('span').textContent;
            const row = sample.cloneNode(true);
            row.querySelector('input[type=hidden]').value = id;
            row.querySelector('.portrait').replaceChildren(...button.cloneNode(true).childNodes);
            row.querySelector('[data-remove]').ariaLabel = name + 'を外す';
            row.querySelectorAll('[data-pool]').forEach(field => {
                // 追加時に既存品の割合を自動で変えない。空の表の最初の1品だけ100%。
                field.value = rows.rows.length ? 0 : 100;
                field.ariaLabel = name + ' ' + field.dataset.label + ' %';
            });
            rows.append(row);
            selected.add(id);
            button.disabled = true;
            update();
            filter();
            status.textContent = name + 'を追加しました。' + status.textContent;
        });
        rows.addEventListener('click', event => {
            const button = event.target.closest('[data-remove]');
            if (!button) return;
            const row = button.closest('tr');
            const id = row.querySelector('[type=hidden]').value;
            selected.delete(id);
            const option = options.querySelector('[data-id="' + id + '"]');
            if (option) option.disabled = false;
            row.remove();
            update();
            filter();
        });
    }

    // 閉じた画面への遅い応答が次に開いた別のボスを上書きしないようにする。
    async function loadForm(params, focus = 'select[name=code]') {
        loading?.abort();
        const controller = new AbortController();
        loading = controller;
        showNotice();
        if (!editor.open) {
            body.textContent = '設定を読み込んでいます…';
            editor.showModal();
        }
        setBusy();
        try {
            const response = await fetch(editor.dataset.url + '?' + new URLSearchParams(params), {
                signal: controller.signal, redirect: 'error', headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok) throw new Error();
            const html = await response.text();
            if (controller.signal.aborted) return;
            // サーバーでエスケープ済みの管理用フォームのみを挿入する。
            body.innerHTML = html;
            const items = JSON.parse(body.querySelector('#drop-items').textContent);
            body.querySelectorAll('[data-drops]').forEach(section => setupDrops(section, items));
            body.scrollTop = 0;
            totals();
        } catch (e) {
            if (controller.signal.aborted) return;
            if (!body.querySelector('form')) body.textContent = '';
            showNotice('設定を読み込めませんでした。もう一度お試しください。', true);
        } finally {
            if (loading === controller) {
                loading = null;
                setBusy();
                body.querySelector(focus)?.focus({ preventScroll:true });
            }
        }
    }

    add.addEventListener('click', () => {
        const code = document.querySelector('.filters [name=code]').value;
        loadForm(code ? {code} : {});
    });
    document.querySelectorAll('[data-copy]').forEach(button => {
        button.addEventListener('click', () => loadForm({copy: button.dataset.copy}));
    });
    body.addEventListener('change', event => {
        const field = event.target;
        if (field.name !== 'code' && field.id !== 'presets') return;
        const next = field.value;
        // 読み込み失敗時は、選択欄と編集中の素材・数値の組み合わせを維持する。
        field.selectedIndex = Array.from(field.options).findIndex(option => option.defaultSelected);
        if (field.selectedIndex < 0) field.selectedIndex = 0;
        if (field.name === 'code') loadForm({code: next});
        else loadForm({code: field.form.elements.code.value, template: next}, '#presets');
    });
    body.addEventListener('input', event => {
        showNotice();
        if (event.target.hasAttribute('data-pool')) totals();
    });
    document.querySelectorAll('dialog').forEach(dialog => {
        dialog.addEventListener('cancel', event => { if (saving) event.preventDefault(); });
        dialog.querySelectorAll('[data-close]').forEach(button => {
            button.addEventListener('click', () => dialog.close());
        });
        dialog.addEventListener('click', event => {
            if (event.target !== dialog || saving) return;
            const rect = dialog.getBoundingClientRect();
            if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) dialog.close();
        });
    });
    editor.addEventListener('close', () => {
        // 閉じた直後に複製を開くと、前のcloseイベントが遅れて届くことがある。
        if (editor.open) return;
        loading?.abort();
        loading = null;
        body.replaceChildren();
    });

    saveAs.addEventListener('click', () => {
        templateForm.reset();
        templateForm.querySelector('[role=alert]').hidden = true;
        naming.showModal();
    });

    // テンプレートは独立したフォームで命名し、未定の場所・日時は登録時にだけ必須とする。
    async function save(event) {
        event.preventDefault();
        if (saving || loading) return;
        const template = event.target === templateForm;
        const form = document.getElementById('boss-form');
        const data = new FormData(form);
        if (!template && !data.get('hex')) {
            showNotice('地図から出現マスを選んでください。', true);
            document.getElementById('pick-cell').focus();
            return;
        }
        if (template) data.set('template_name', templateForm.elements.template_name.value);
        // 多数の品目を選んでもPHPのフォーム変数数上限で後半の割合が欠けないようJSONで送る。
        const payload = Object.fromEntries(Array.from(data).filter(([key]) => !key.includes('[')));
        payload.drop_ids = [0, 1].map(group => data.getAll('drop_ids[' + group + '][]'));
        payload.rates = [0, 1, 2].map(pool =>
            Array.from(form.querySelectorAll('[data-pool="' + pool + '"]'), field => field.value));
        saving = true;
        setBusy();
        showNotice();
        const error = templateForm.querySelector('[role=alert]');
        error.hidden = true;
        try {
            const response = await fetch(event.target.action, {
                method:'POST', body:JSON.stringify(payload), headers:{Accept:'application/json','Content-Type':'application/json'}, redirect:'error',
            });
            const result = await response.json();
            if (response.status === 422) {
                const messages = result.errors;
                if (template && messages.template_name) {
                    error.textContent = messages.template_name[0];
                    error.hidden = false;
                    templateForm.elements.template_name.focus();
                } else {
                    if (template) naming.close();
                    showNotice(Object.values(messages).flat().join('\n'), true);
                }
                return;
            }
            if (!response.ok) throw new Error();
            if (!template) {
                window.location.assign(document.querySelector('.filters').action);
                return;
            }
            const presets = document.getElementById('presets');
            for (const option of presets.options) option.defaultSelected = false;
            presets.add(new Option(result.name, result.id, true, true));
            naming.close();
            showNotice('「' + result.name + '」を保存しました。出現はまだ登録されていません。');
        } catch (e) {
            if (template) naming.close();
            showNotice('保存結果を確認できませんでした。再度保存する前に登録状況を確認してください。', true);
        } finally {
            saving = false;
            setBusy();
        }
    }
    templateForm.addEventListener('submit', save);
    editor.addEventListener('submit', save);
})();
</script>
