<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OpeningStockEntry extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'unit_cost_minor' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Posted opening stock cannot be edited.'));
        static::deleting(fn () => throw new \LogicException('Posted opening stock cannot be deleted.'));
    }
}
