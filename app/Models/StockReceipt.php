<?php

namespace App\Models;

use App\Models\Concerns\PostedRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockReceipt extends Model
{
    use PostedRecord;

    public $timestamps = false;
    protected $guarded = ['id'];

    protected $casts = ['exchange_rate_snapshot' => 'array'];

    public function lines(): HasMany
    {
        return $this->hasMany(StockReceiptLine::class);
    }
}
