<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 指定部位数をそろえたときに発動するセット効果。 */
class EquipmentSetEffect extends Model
{
    public $timestamps = false;

    protected $fillable = ['required_pieces', 'stat_code', 'operation', 'value'];

    protected function casts(): array
    {
        return ['required_pieces' => 'integer', 'value' => 'decimal:4'];
    }

    public function equipmentSet(): BelongsTo
    {
        return $this->belongsTo(EquipmentSet::class, 'set_id');
    }
}
