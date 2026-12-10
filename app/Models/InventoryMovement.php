<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InventoryMovement extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quantity_delta' => 'integer', 'value_delta_minor' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Inventory movements are append-only.'));
        static::deleting(fn () => throw new \LogicException('Inventory movements are append-only.'));
    }
}
