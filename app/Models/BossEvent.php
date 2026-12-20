<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// 時刻はサーバーのUNIX秒に統一し、プロセスをまたいでも同じ境界で裁定する。
final class BossEvent extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['rules' => 'array'];
}
