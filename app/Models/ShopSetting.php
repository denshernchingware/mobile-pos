<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShopSetting extends Model
{
    public const ID = 1;

    public $incrementing = false;

    protected $fillable = ['currency', 'timezone', 'till_label'];
}
