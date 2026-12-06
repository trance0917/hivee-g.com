<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class UserFollow extends Model
{
    use SoftDeletes;

    protected $fillable = ['follower_id', 'followed_id'];
}
