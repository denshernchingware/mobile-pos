<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Models\Concerns\PostedRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sale extends Model
{
    use PostedRecord;

    public $timestamps = false;
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payment_method' => PaymentMethod::class, 'total_minor' => 'integer', 'cost_minor' => 'integer',
            'native_tender_minor' => 'integer', 'exchange_rate_snapshot' => 'array'];
    }

    public function getReferenceAttribute(): string
    {
        return 'SALE-'.$this->getKey();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SaleLine::class);
    }
}
