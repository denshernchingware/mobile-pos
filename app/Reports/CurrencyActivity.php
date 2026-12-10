<?php

namespace App\Reports;

use App\Models\{CashMovement, PostingReversal};
use Brick\Math\BigInteger;

final class CurrencyActivity
{
    public static function salesTender(string $from, string $to, ?int $actorId = null): array
    {
        $groups = [];
        $records = PostedFinancials::sales($from, $to)->select(['payment_method', 'tender_currency', 'native_tender_minor', 'total_minor']);
        if ($actorId !== null) {
            $records->where('actor_id', $actorId);
        }
        foreach ($records->toBase()->cursor() as $row) {
            self::addSale($groups, $row, 1);
        }
        if ($actorId === null) {
            $reversals = PostingReversal::query()->join('sales', 'sales.id', '=', 'posting_reversals.original_id')
                ->where('posting_reversals.original_type', 'sale')->whereBetween('posting_reversals.business_date', [$from, $to])
                ->select(['sales.payment_method', 'sales.tender_currency', 'sales.native_tender_minor', 'posting_reversals.total_minor']);
            foreach ($reversals->toBase()->cursor() as $row) {
                self::addSale($groups, $row, -1);
            }
        }

        ksort($groups);
        foreach ($groups as &$channels) {
            ksort($channels);
        }
        unset($channels);

        return $groups;
    }

    public static function operatorCash(string $from, string $to, int $actorId, string $baseCurrency): array
    {
        $totals = [];
        $rows = CashMovement::query()->join('till_days', 'till_days.id', '=', 'cash_movements.till_day_id')
            ->where('cash_movements.actor_id', $actorId)->whereBetween('till_days.business_date', [$from,$to])
            ->select(['cash_movements.currency', 'cash_movements.native_amount_delta_minor', 'cash_movements.amount_delta_minor']);
        foreach ($rows->toBase()->cursor() as $row) {
            $currency = $row->currency === 'ZWG' ? 'ZWG' : $baseCurrency;
            $totals[$currency] = ($totals[$currency] ?? BigInteger::zero())
                ->plus($row->native_amount_delta_minor ?? $row->amount_delta_minor);
        }
        ksort($totals);

        return $totals;
    }

    private static function addSale(array &$groups, object $row, int $sign): void
    {
        $currency = $row->tender_currency ?? 'Legacy tender not recorded';
        $rowTotal = $groups[$currency][$row->payment_method] ?? ['native'=>BigInteger::zero(),'base'=>BigInteger::zero()];
        $rowTotal['native'] = $rowTotal['native']->plus(BigInteger::of($row->native_tender_minor ?? $row->total_minor)->multipliedBy($sign));
        $rowTotal['base'] = $rowTotal['base']->plus(BigInteger::of($row->total_minor)->multipliedBy($sign));
        $groups[$currency][$row->payment_method] = $rowTotal;
    }
}
