<?php
namespace App\Reports;

use Carbon\CarbonImmutable;

final class ReportPeriod
{
    public static function rules(CarbonImmutable $today): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.$today->toDateString()],
        ];
    }
}
