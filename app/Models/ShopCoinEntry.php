<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShopCoinEntry extends Model
{
    public $timestamps = false;

    protected $visible = ['delta', 'balance_after'];

    protected function casts(): array
    {
        return ['delta' => 'integer', 'balance_after' => 'integer'];
    }
}
