<?php

return [
    // 初回入村には適用しない。移籍した時点の時間数で、次回の解禁日時を確定する。
    'transfer_cooldown_hours' => max(0, (int) env('VILLAGE_TRANSFER_COOLDOWN_HOURS', 168)),

    // 収穫物1個あたりの奉納EXP。妖精の収穫経験値とは別に、村の成長速度を調整する。
    'offering' => [
        'enabled' => env('VILLAGE_OFFERING_ENABLED', true),
        'exp' => ['normal' => 10, 'rare' => 30, 'super_rare' => 100, 'epic' => 300],
        // 5日ごとに全村共通で選ばれる品にのみ適用。100で通常と同じ。
        'preference_percent' => 120,
        'special_percent' => 150,
    ],
];
