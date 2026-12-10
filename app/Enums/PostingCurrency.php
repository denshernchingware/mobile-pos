<?php

namespace App\Enums;

enum PostingCurrency: string
{
    case USD = 'USD';
    case ZWG = 'ZWG';

    public const BASE = self::USD;

    public function label(): string
    {
        return match ($this) {
            self::USD => 'USD (US dollar)',
            self::ZWG => 'ZWG (ZiG)',
        };
    }

    public function minorUnitScale(): int
    {
        return 2;
    }
}
