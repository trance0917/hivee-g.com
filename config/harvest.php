<?php

return [
    'drop_rates' => [
        // エピックは全体に対する確率。100 = 1%、per_level はLv2からの加算量。
        'epic' => ['base' => 100, 'per_level' => 1],
        // エピックを除いた各系統のLv1配分。各系統をノーマル85%、レア13%、スーパーレア2%に配る。
        'base_weights' => ['normal' => 85, 'rare' => 13, 'super_rare' => 2],
        // 各系統内でレベルごとにノーマルから移す確率。1 = 0.01ポイント。
        'per_level' => ['rare' => 5, 'super_rare' => 2],
    ],
];
