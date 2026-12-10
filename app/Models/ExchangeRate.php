<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ExchangeRate extends Model
{
    public $timestamps = false;

    protected $fillable = ['base_currency', 'quote_currency', 'effective_date', 'version', 'quote_per_base', 'actor_id', 'recorded_at'];

    protected $casts = ['version' => 'integer'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Published exchange rates are append-only.'));
        static::deleting(fn () => throw new \LogicException('Published exchange rates are append-only.'));
    }
}
