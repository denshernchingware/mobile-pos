<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case Card = 'card';
    case MobileMoney = 'mobile_money';
    case EcoCash = 'ecocash';
    case OneMoney = 'onemoney';
    case BankTransfer = 'bank_transfer';
    case Other = 'other';

    public static function options(): array
    {
        return ['cash' => 'Cash', 'card' => 'Card', 'mobile_money' => 'Mobile money',
            'bank_transfer' => 'Bank transfer', 'other' => 'Other noncash', 'ecocash' => 'EcoCash', 'onemoney' => 'OneMoney'];
    }

    public function requiresMulticurrency(): bool
    {
        return $this === self::EcoCash || $this === self::OneMoney;
    }

    public static function optionsForPosting(bool $enabled): array
    {
        return $enabled ? self::options() : array_diff_key(self::options(), [self::EcoCash->value => true, self::OneMoney->value => true]);
    }
}
