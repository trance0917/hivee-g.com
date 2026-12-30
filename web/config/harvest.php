<?php

return [
    'solo_preparation_seconds' => max(1, (int) env('HARVEST_SOLO_PREPARATION_SECONDS', 60)),

    'drop_rates' => [
        // エピックは全体に対する確率。100 = 1%、per_level はLv2からの加算量。
        'epic' => ['base' => 60, 'per_level' => 1],
        // 全体の0.40%をノーマル専用に確保する。得意系統と他系統の配分は2対1。
        'normal_only_bps' => 40,
        // 残りの確率を各系統で85：13：2に配る。
        'base_weights' => ['normal' => 85, 'rare' => 13, 'super_rare' => 2],
        // 各系統内でレベルごとにノーマルから移す確率。1 = 0.01ポイント。
        'per_level' => ['rare' => 5, 'super_rare' => 2],
    ],
];
