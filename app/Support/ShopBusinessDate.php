<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

final class ShopBusinessDate
{
    public static function forInstant(DateTimeInterface $instant, string $timezone): string
    {
        return CarbonImmutable::instance($instant)->setTimezone($timezone)->toDateString();
    }
}
