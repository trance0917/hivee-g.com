<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>設定 | Hivee</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-[#f8f8f4] text-slate-900">
    @php
        // 担当する作業ごとに入口をまとめる。アクセス権は各リンク先の管理ルートで判定する。
        $groups = [
            // 売上は本番の入金、取引履歴はテストや失効を含む台帳。
            '運営・決済' => [
                'icon' => 'M3 3v18h18 M7 17v-5 M12 17V6 M17 17V9',
                'links' => [
                    'settings.operations' => '運営ダッシュボード',
                    'settings.purchases' => 'コイン購入履歴',
                    'settings.ledger' => 'コイン取引履歴',
                    'settings.sales' => '売上管理',
                    'settings.support' => 'お問い合わせ',
                ],
            ],
            'ユーザー管理' => [
                'icon' => 'M15 21v-2a5 5 0 0 0-5-5H7a5 5 0 0 0-5 5v2 M12 7a3.5 3.5 0 1 1-7 0 3.5 3.5 0 1 1 7 0 M16 4a3.5 3.5 0 0 1 0 6.5 M18 14a5 5 0 0 1 4 5v2',
                // ユーザーの確認と作成を設定トップから直接開けるようにする。
                'links' => [
                    'settings.users.index' => 'ユーザー一覧',
                    'settings.users.create' => 'テストユーザーを作成',
                ],
            ],
            '通報・チャット' => [
                'icon' => 'M4 3h16a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H9l-6 4V5a2 2 0 0 1 1-2Z M12.5 7v4 M12.5 14h.01',
                // 通報の確認とチャット禁止の設定は別の操作として扱う。
                'links' => [
                    'settings.reports.index' => '通報の管理',
                    'settings.chat-control.index' => 'チャット禁止の管理',
                ],
            ],
            'イベント・報酬' => [
                'icon' => 'M5 5h14a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2Z M7 3v4 M17 3v4 M3 10h18 M9 15l2 2 4-4',
                'links' => [
                    // トップに公開する記事を個人宛てのお知らせと区別する。
                    'settings.announcements.index' => 'トップのお知らせ',
                    // 出現場所と報酬は開催単位で登録する。
                    'settings.bosses' => 'ボス討伐の管理',
                    'settings.treasures' => '隠し宝箱',
                    'settings.gifts' => 'プレゼント管理',
                    'settings.forge' => '討伐工房の必要素材数',
                    // ログイン間隔が空いても日数を引き継ぐので、受取画面と呼び名を揃える。
                    'settings.login-bonuses.index' => '通算ログインボーナス',
                ],
            ],
            '村・精霊樹' => [
                'icon' => 'M2 11 12 3l10 8 M5 9v12h14V9 M10 21v-7h4v7',
                'links' => [
                    // 入村可否も既存の村エディターで編集する。
                    'settings.villages' => '村の開村設定・登録・削除',
                    // 見た目の比較と、全村に反映される成長条件の変更を分ける。
                    'settings.spirit-tree.index' => '精霊樹の成長条件',
                    // 奉納数による成長と、個人の累計祝福報酬を分けて管理する。
                    'settings.blessings.index' => '祝福の累計報酬',
                    'settings.spirit-tree-sizes' => '精霊樹のサイズ比較',
                ],
            ],
            '収穫・アイテム' => [
                'icon' => 'M20 3C16 6 4 2 4 13a7 7 0 0 0 7 7c9 0 11-10 9-17Z M2 22 15 9',
                'links' => [
                    'settings.items.index' => 'アイテムマスタ管理',
                    // 村独自の設定とは別に、通常の地形ごとの全枠を比較する。
                    'settings.terrain-drops.index' => '地形別ドロップ一覧',
                    'settings.terrain-harvest.index' => '地形別の収穫時間',
                    // 限定品の確率と残数は村ごとに分けて管理する。
                    'settings.village-drops.index' => '村独自ドロップ（妖精・GPS）',
                ],
            ],
            'ショップ' => [
                'icon' => 'M5 3h14l3 7a3.4 3.4 0 0 1-6.7 0 3.3 3.3 0 0 1-6.6 0A3.4 3.4 0 0 1 2 10Z M4 13v8h16v-8 M10 21v-5h4v5',
                'links' => [
                    'settings.bundles.index' => 'ショップのセット商品',
                    'settings.gachas.index' => '有料ガチャ管理',
                ],
            ],
        ];
    @endphp
    <main class="mx-auto max-w-6xl px-4 py-6 sm:px-6 sm:py-10">
        <header class="mb-5 flex items-center justify-between gap-3 border-b border-[#d8dccc] pb-4 sm:mb-7">
            <h1 class="flex items-center gap-2.5 text-2xl font-bold tracking-wide text-[#173f36] sm:text-3xl">
                <svg class="size-9 sm:size-10" viewBox="0 0 40 40" fill="none" aria-hidden="true">
                    <path d="M20 1 36.5 10.5v19L20 39 3.5 29.5v-19Z" fill="currentColor"/>
                    <path d="M12 13v14m16-14v14M12 20h16" stroke="#f3d89c" stroke-width="2.5" stroke-linecap="round"/>
                    <path d="m20 14 4 6-4 6-4-6Z" fill="#f3d89c"/>
                </svg>
                Hivee 設定
            </h1>
            <button id="toggle-groups" type="button" hidden aria-controls="settings-groups"
                    class="min-h-10 rounded-md border border-[#cbd6ce] bg-white px-3 text-sm font-semibold text-[#285247] hover:bg-emerald-50 focus-visible:outline-2 focus-visible:outline-teal-700"></button>
        </header>
        <nav id="settings-groups" aria-label="役割別メニュー" class="grid items-start gap-3 sm:grid-cols-2 sm:gap-5 lg:grid-cols-3">
            @foreach ($groups as $title => $group)
                <details open class="group overflow-hidden rounded-xl border border-[#d8dfda] bg-white shadow-xs">
                    <summary class="flex min-h-14 cursor-pointer list-none items-center gap-3 bg-[#edf3ef] px-4 py-3 text-[#214b41] hover:bg-[#e3eee7] focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-teal-700 [&::-webkit-details-marker]:hidden">
                        <svg aria-hidden="true" class="size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <path d="{{ $group['icon'] }}"/>
                        </svg>
                        <span class="grow text-base font-bold tracking-wide">{{ $title }}</span>
                        <svg aria-hidden="true" class="size-4 shrink-0 group-open:rotate-180" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5">
                            <path d="m3 6 5 5 5-5"/>
                        </svg>
                    </summary>
                    <ul class="divide-y divide-stone-100 border-t border-[#d8dfda]">
                        @foreach ($group['links'] as $route => $label)
                            <li>
                                <a href="{{ route($route) }}" class="flex min-h-12 items-center justify-between gap-2 px-4 py-2.5 text-[15px] hover:bg-amber-50 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-teal-700">
                                    {{ $label }}
                                    <svg aria-hidden="true" class="size-4 shrink-0 text-[#99753b]" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5">
                                        <path d="m6 3 5 5-5 5"/>
                                    </svg>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </details>
            @endforeach
        </nav>
    </main>
    <script>
        // スマホの初期表示はユーザー管理だけ開く。スクリプトが無効でも各見出しから開閉できる。
        const sections = [...document.querySelectorAll('#settings-groups details')];
        const toggle = document.getElementById('toggle-groups');
        const allOpen = () => sections.every(section => section.open);
        const updateLabel = () => { toggle.textContent = allOpen() ? 'すべて閉じる' : 'すべて開く'; };
        if (window.matchMedia('(width < 40rem)').matches) {
            sections.slice(1).forEach(section => section.open = false);
        }
        sections.forEach(section => section.addEventListener('toggle', updateLabel));
        toggle.addEventListener('click', () => {
            const open = !allOpen();
            sections.forEach(section => section.open = open);
            updateLabel();
        });
        updateLabel();
        toggle.hidden = false;
    </script>
</body>
</html>
