<?php

namespace App\Support;

use App\Models\InventoryMovement;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;

final class InventoryValuation
{
    public static function forProduct(int $productId): array
    {
        $stock = InventoryMovement::query()->where('product_id', $productId)
            ->selectRaw('COUNT(*) AS movement_count, COUNT(value_delta_minor) AS known_count, SUM(quantity_delta) AS stock_quantity, SUM(value_delta_minor) AS known_value')
            ->firstOrFail();
        $quantity = (int) $stock->stock_quantity;
        $value = (int) $stock->movement_count === (int) $stock->known_count ? (int) $stock->known_value : null;

        return ['quantity' => $quantity, 'value_minor' => $value, 'average_minor' => $quantity > 0 && $value !== null
            ? BigInteger::of($value)->dividedBy($quantity, RoundingMode::HalfUp)->toInt() : null];
    }
}
