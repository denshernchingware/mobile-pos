<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case Card = 'card';
    case MobileMoney = 'mobile_money';
    case BankTransfer = 'bank_transfer';
    case Other = 'other';

    public static function options(): array
    {
        return ['cash' => 'Cash', 'card' => 'Card', 'mobile_money' => 'Mobile money',
            'bank_transfer' => 'Bank transfer', 'other' => 'Other noncash'];
    }
}
