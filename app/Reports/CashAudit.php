<?php

namespace App\Reports;

use App\Enums\PostingCurrency;
use App\Models\TillDay;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;

final class CashAudit
{
    public static function day(TillDay $till, string $baseCurrency): array
    {
        $close = $till->close;
        $currencies = [$baseCurrency => [
            'opening' => $till->opening_amount_minor, 'expected' => $close?->expected_amount_minor ?? $till->expectedMinor(),
            'counted' => $close?->counted_amount_minor, 'variance' => $close?->variance_minor,
        ]];
        $tracksZwg = $till->opening_zwg_minor !== null || ($till->getAttribute('has_zwg_movements') ?? $till->tracksZwg());
        if ($tracksZwg || $close?->counted_zwg_minor !== null) {
            $currencies['ZWG'] = [
                'opening' => $till->opening_zwg_minor, 'expected' => $close?->expected_zwg_minor ?? $till->expectedFor(PostingCurrency::ZWG),
                'counted' => $close?->counted_zwg_minor, 'variance' => $close?->variance_zwg_minor,
            ];
        }
        $complete = $close !== null && !in_array(null, array_column($currencies, 'variance'), true);

        return [
            'day' => $till->business_date,
            'status' => $complete ? 'Closed' : ($close ? 'Incomplete close' : 'Not closed'),
            'currencies' => $currencies,
            'combined' => $complete ? ($close->combined_base_variance_minor ?? $close->variance_minor) : null,
            'quote' => $close?->exchange_rate_snapshot['quote_per_base'] ?? null,
        ];
    }

    public static function period(string $from, string $to, string $baseCurrency): array
    {
        $days = TillDay::query()->with('close')->withExists(['movements as has_zwg_movements' => fn ($query) => $query->where('currency','ZWG')])->whereBetween('business_date', [$from,$to])->orderBy('business_date')
            ->get()->map(fn (TillDay $till) => self::day($till, $baseCurrency));
        $daysWithoutOpening = (int) CarbonImmutable::parse($from, 'UTC')->diffInDays(CarbonImmutable::parse($to,'UTC')) + 1 - $days->count();
        $totals = [];
        $closed = $open = $incomplete = $mismatches = 0;
        $combined = BigInteger::zero();
        foreach ($days as $day) {
            $day['status'] === 'Closed' ? ++$closed : ($day['status'] === 'Not closed' ? ++$open : ++$incomplete);
            if ($day['combined'] !== null) {
                $combined = $combined->plus($day['combined']);
            }
            $hasMismatch = false;
            foreach ($day['currencies'] as $currency=>$amounts) {
                $totals[$currency] ??= ['short'=>BigInteger::zero(),'over'=>BigInteger::zero(),'missing'=>0];
                if ($amounts['variance'] === null) {
                    ++$totals[$currency]['missing'];
                    continue;
                }
                $variance = BigInteger::of($amounts['variance']);
                $hasMismatch = $hasMismatch || !$variance->isZero();
                $side = $variance->isNegative() ? 'short' : 'over';
                $totals[$currency][$side] = $totals[$currency][$side]->plus($variance->abs());
            }
            $mismatches += (int) $hasMismatch;
        }

        return compact('days','daysWithoutOpening','totals','closed','open','incomplete','mismatches')
            + ['combined'=>$closed ? $combined : null];
    }
}
