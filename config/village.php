<?php

return [
    // 初回入村には適用しない。移籍した時点の時間数で、次回の解禁日時を確定する。
    'transfer_cooldown_hours' => max(0, (int) env('VILLAGE_TRANSFER_COOLDOWN_HOURS', 168)),
];
