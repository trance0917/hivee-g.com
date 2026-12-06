<?php

return [
    // 実課金への移行時も、開発用の即時付与は明示した環境だけで有効にする。
    'mock_payments' => env('SHOP_MOCK_PAYMENTS', in_array(env('APP_ENV'), ['local', 'testing'], true)),
    // 現在1体所有しているときの追加価格から、9体所有時の追加価格まで順に並べる。
    'fairy_prices' => [600, 900, 1200, 1500, 1800, 2100, 2400, 2700, 3000],
    // キーは基本コイン数。価格は日本円、ボーナス率は整数の百分率。
    'packs' => [
        100 => [160, 0], 300 => [480, 0], 500 => [800, 0], 1000 => [1600, 0],
        2000 => [3200, 5], 3000 => [4800, 7], 5000 => [8000, 10],
        10000 => [16000, 15], 18750 => [30000, 20],
    ],
    // 販売対象だけを掲載。装備の部位は equipment_definitions を参照する。
    'products' => [
        'leafdew_nectar' => ['price' => 30, 'filter' => 'character'],
        'moonlight_nectar' => ['price' => 50, 'filter' => 'character'],
        'starcrown_nectar' => ['price' => 80, 'filter' => 'character'],
        'twig_bow' => ['price' => 100],
        'amber_sword' => ['price' => 100],
        'bud_staff' => ['price' => 100],
        'leaf_sickle' => ['price' => 100],
        'twin_harvest_bell' => ['price' => 50, 'filter' => 'character'],
        'golden_harvest_bells' => ['price' => 90, 'filter' => 'character'],
        'midnight_harvest_bells' => ['price' => 130, 'filter' => 'character'],
        'warehouse_expansion_ticket' => ['price' => 100, 'filter' => 'user'],
    ],
];
