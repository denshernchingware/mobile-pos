<?php

namespace App\Reports;

use App\Models\OperatingExpense;
use App\Models\PostingReversal;
use App\Models\Sale;
use Brick\Math\BigInteger;
use Illuminate\Database\Eloquent\Builder;

final class PostedFinancials
{
    public static function sales(string $from, string $to): Builder
    {
        return Sale::query()->whereBetween('business_date', [$from,$to]);
    }

    public static function expenses(string $from, string $to): Builder
    {
        return OperatingExpense::query()->whereBetween('business_date', [$from,$to]);
    }

    public static function reversals(string $kind, string $from, string $to): Builder
    {
        return PostingReversal::query()->where('original_type',$kind)->whereBetween('business_date',[$from,$to]);
    }

    public static function total(Builder $query, string $column): BigInteger
    {
        $total = BigInteger::zero();
        foreach ($query->select($column)->cursor() as $record) {
            $total = $total->plus($record->{$column} ?? 0);
        }
        return $total;
    }

    public static function netSales(string $from, string $to): BigInteger
    {
        return self::total(self::sales($from,$to),'total_minor')->minus(self::total(self::reversals('sale',$from,$to),'total_minor'));
    }

    public static function netExpenses(string $from, string $to): BigInteger
    {
        return self::total(self::expenses($from,$to),'amount_minor')->minus(self::total(self::reversals('operating_expense',$from,$to),'total_minor'));
    }
}
