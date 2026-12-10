<?php
namespace App\Http\Controllers;

use App\Models\{ShopSetting, User};
use App\Reports\{CashAudit, CurrencyActivity, OwnerKpis, ReportPeriod};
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
        [$kpis, $cashAudit, $tender] = DB::transaction(function () use ($from, $to, $today, $sections, $settings) {
            $kpis = OwnerKpis::build($from, $to, $today);
            $cashAudit = in_array('cash', $sections, true) ? CashAudit::period($from, $to, $settings->currency) : null;
            $tender = in_array('sales', $sections, true) ? CurrencyActivity::salesTender($from, $to) : [];
            return [$kpis, $cashAudit, $tender];
        }, 3);

        return $pdf->download('filament.pages.period-report-pdf', compact('from', 'to', 'sections', 'kpis', 'cashAudit', 'tender', 'settings'),
            "shop-report-{$from}-to-{$to}.pdf");
    }
}
