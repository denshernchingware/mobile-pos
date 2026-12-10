<?php

namespace App\Support;

use App\Enums\PostingCurrency;
use App\Models\ShopSetting;
use Brick\Math\BigInteger;
use Illuminate\Validation\ValidationException;

final class NativeTill
{
    public static function enabled(?ShopSetting $settings): bool
    {
        return (bool) config('pos.multicurrency_enabled') && $settings?->currency === PostingCurrency::BASE->value;
    }

    public static function checkAmount(BigInteger $amount, string $field = 'amount_minor'): int
    {
        if ($amount->isLessThan(PHP_INT_MIN) || $amount->isGreaterThan(PHP_INT_MAX)) {
            throw ValidationException::withMessages([$field => 'This cash total exceeds the supported range.']);
        }

        return $amount->toInt();
    }

    public static function assertEnabled(ShopSetting $settings, string $field): void
    {
        if (!self::enabled($settings)) {
            throw ValidationException::withMessages([$field => 'ZiG till posting is disabled.']);
        }
    }
}
