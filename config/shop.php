<?php

return [
    // 鍵と署名シークレットが揃い明示的に有効にした環境だけCheckoutを開く。
    'stripe' => [
        'enabled' => env('SHOP_STRIPE_ENABLED', false),
        'secret' => env('STRIPE_SECRET_KEY'),
        'webhook' => env('STRIPE_WEBHOOK_SECRET'),
        // 切替前に受けた注文は再送時も従来の形式を使う。未設定ならサンドボックスのカタログを利用しない。
        'sandbox_catalog_from' => env('SHOP_STRIPE_SANDBOX_CATALOG_FROM'),
        // Hiveeサンドボックス専用。基本数:税込円:ボーナス数をキーにし、改定時も旧注文の対応を残す。
        'sandbox_prices' => [
            '100:160:0' => 'price_1Up7nM2WNeo9qGS9FdKlrMKa',
            '300:480:0' => 'price_1Up7nc2WNeo9qGS9MHzK18XX',
            '500:800:0' => 'price_1Up7nh2WNeo9qGS9gWgjiGDV',
            '1000:1600:0' => 'price_1Up7nm2WNeo9qGS9XIOKAWJT',
            '2000:3200:100' => 'price_1Up7nr2WNeo9qGS9FAFfd8AW',
            '3000:4800:210' => 'price_1Up7nv2WNeo9qGS99V7G4qFd',
            '5000:8000:500' => 'price_1Up7ny2WNeo9qGS97XhmVgNZ',
            '10000:16000:1500' => 'price_1Up7o32WNeo9qGS9N2dTHKRj',
            '18750:30000:3750' => 'price_1Up7o92WNeo9qGS99lqtjrwu',
            '31250:50000:7812' => 'price_1Up7y92WNeo9qGS9xEJ0x2Dx',
        ],
    ],
    // 実課金への移行時も、開発用の即時付与は明示した環境だけで有効にする。
    'mock_payments' => env('SHOP_MOCK_PAYMENTS', in_array(env('APP_ENV'), ['local', 'testing'], true)),
    // 現在1体所有しているときの追加価格から、9体所有時の追加価格まで順に並べる。
    'fairy_prices' => [600, 900, 1200, 1500, 1800, 2100, 2400, 2700, 3000],
    // キーは基本コイン数。価格は日本円、ボーナス率は整数の百分率。
    'packs' => [
        100 => [160, 0], 300 => [480, 0], 500 => [800, 0], 1000 => [1600, 0],
        2000 => [3200, 5], 3000 => [4800, 7], 5000 => [8000, 10],
        10000 => [16000, 15], 18750 => [30000, 20],
        // 31,250の25%は既存の整数計算で端数を切り捨て、7,812コインを加算する。
        31250 => [50000, 25],
    ],
    // 販売候補と絞り込み。単価は items.shop_price_coins、装備の部位は equipment_definitions を参照する。
    'products' => [
        'leafdew_nectar' => ['filter' => 'character', 'bulk' => true],
        'moonlight_nectar' => ['filter' => 'character', 'bulk' => true],
        'starcrown_nectar' => ['filter' => 'character', 'bulk' => true],
        'twig_bow' => [],
        'amber_sword' => [],
        'bud_staff' => [],
        'leaf_sickle' => [],
        'twin_harvest_bell' => ['filter' => 'character', 'bulk' => true],
        'golden_harvest_bells' => ['filter' => 'character', 'bulk' => true],
        'midnight_harvest_bells' => ['filter' => 'character', 'bulk' => true],
        'warehouse_expansion_ticket' => ['filter' => 'user'],
        'basket_eagle' => ['filter' => 'user', 'bulk' => true],
        'village_transfer_reset_ticket' => ['filter' => 'user'],
        // 討伐の持ち込み品と回復品だけを販売する。報酬素材や今後追加する品は自動で売り出さない。
        ...array_fill_keys([
            'boss_fruit_10', 'boss_fruit_30', 'boss_fruit_50',
            'boss_wing_1', 'boss_wing_2', 'boss_wing_3',
            'boss_dew_10', 'boss_dew_30', 'boss_dew_50',
            'boss_guard_20', 'boss_guard_40', 'boss_guard_60',
            'boss_heal_30', 'boss_heal_50', 'boss_heal_100', 'boss_heal_200',
        ], ['filter' => 'boss', 'bulk' => true]),
    ],
];
