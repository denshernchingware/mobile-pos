<?php
namespace App\Http\Controllers;

use App\Models\{ShopSetting, TillDay, User};
use App\Reports\{OwnerKpis, ReportPeriod};
use App\Support\LocalPdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\{Request, Response};
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Validation\Rule;

final class PeriodReportController
{
    public const SECTIONS = [
        'sales' => 'Sales and payment mix',
        'profit' => 'Expenses and estimated profit',
        'cash' => 'Till reconciliation',
        'stock' => 'Physical stock discrepancies',
    ];

    public function __invoke(Request $request, LocalPdf $pdf): Response
    {
        $owner = $request->user();
        abort_unless($owner instanceof User && $owner->isOwner(), 403);
        $settings = ShopSetting::query()->find(ShopSetting::ID);
        abort_unless($settings?->timezone && $settings->currency, 422, 'Set the shop currency and timezone first.');
        $today = CarbonImmutable::now($settings->timezone);
        $validator = Validator::make($request->query(), ReportPeriod::rules($today) + [
            'sections' => ['required', 'array', 'list', 'min:1', 'max:4'],
            'sections.*' => ['required', 'string', 'distinct', Rule::in(array_keys(self::SECTIONS))],
        ]);

        abort_if($validator->fails(), 422, 'Choose a valid date range and at least one report section.');
        $data = $validator->validated();
        $from = $data['from'];
        $to = $data['to'];
        abort_if(CarbonImmutable::parse($from, $settings->timezone)->diffInDays(CarbonImmutable::parse($to, $settings->timezone)) > 365,
            422, 'Choose no more than 366 calendar days per PDF.');
        $sections = array_values(array_intersect(array_keys(self::SECTIONS), $data['sections']));
        [$kpis, $tills] = DB::transaction(function () use ($from, $to, $today, $sections) {
            $kpis = OwnerKpis::build($from, $to, $today);
            $tills = in_array('cash', $sections, true) ? TillDay::query()->with('close')
                ->whereBetween('business_date', [$from, $to])->orderBy('business_date')->get()->map(fn ($till) => [
                    'day'=>$till->business_date, 'expected'=>$till->close?->expected_amount_minor ?? $till->expectedMinor(),
                    'counted'=>$till->close?->counted_amount_minor, 'variance'=>$till->close?->variance_minor,
                ]) : collect();
            return [$kpis, $tills];
        }, 3);

        return $pdf->download('filament.pages.period-report-pdf', compact('from', 'to', 'sections', 'kpis', 'tills', 'settings'),
            "shop-report-{$from}-to-{$to}.pdf");
    }
}
