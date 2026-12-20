<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** 注文内容は購入当時の値を保持し、後日の価格・品名の変更から明細を守る。 */
class ShopOrder extends Model
{
    public $timestamps = false;

    // Stripe側の照合に使う番号は管理者用。プレイヤーにはHivee取引番号を返す。
    protected $hidden = ['id', 'user_id', 'provider_reference', 'payment_intent', 'stripe_live'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime', 'bundle_details' => 'array', 'gacha_details' => 'array'];
    }

    public function entry(): HasOne
    {
        return $this->hasOne(ShopCoinEntry::class, 'order_id');
    }
}
