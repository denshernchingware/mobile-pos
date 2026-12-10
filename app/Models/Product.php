<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    protected $fillable = ['sku', 'name', 'unit', 'sale_price_minor', 'low_stock_threshold', 'is_active'];

    public function stockMovements(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(InventoryMovement::class);
    }

    protected function casts(): array
    {
        return ['sale_price_minor' => 'integer', 'low_stock_threshold' => 'integer', 'is_active' => 'boolean'];
    }
}
