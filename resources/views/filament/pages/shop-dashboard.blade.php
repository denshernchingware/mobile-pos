<x-filament-panels::page>
    <style>
        .pos-dashboard { container-type: inline-size; }
        .pos-dashboard .pos-filters { display:flex; flex-wrap:wrap; align-items:end; gap:.75rem; margin:0 0 1rem; }
        .pos-dashboard .pos-filters label { display:grid; gap:.25rem; }
        .pos-dashboard .pos-sales-cards, .pos-dashboard .pos-detail-cards, .pos-dashboard .pos-dashboard-charts { display:grid; grid-template-columns:minmax(0,1fr); gap:1rem; margin-block:1rem; }
        .pos-dashboard .pos-sales-cards > *, .pos-dashboard .pos-detail-cards > *, .pos-dashboard .pos-dashboard-charts > * { min-width:0; overflow-wrap:anywhere; }
        .pos-dashboard .pos-trend-controls { display:flex; gap:.5rem; flex-wrap:wrap; margin-block-end:.75rem; }
        .pos-dashboard .pos-trend-scroll { max-width:100%; overflow-x:auto; margin-top:.5rem; }
        .pos-dashboard .pos-trend-axis { font:10px system-ui,sans-serif; fill:currentColor; }
        .pos-dashboard .pos-trend-note { font-size:.875rem; opacity:.8; }
        .pos-dashboard .pos-kpi-value { font-size:1.6rem; line-height:1.2; font-weight:650; font-variant-numeric:tabular-nums; }
        .pos-dashboard svg[data-chart=tender-doughnut] { display:block; width:min(100%, 10rem); height:auto; margin-inline:auto; }
        .pos-dashboard svg[data-chart=product-bar] { display:block; width:100%; margin-bottom:.5rem; }
        .pos-dashboard .pos-detail-cards, .pos-dashboard .pos-dashboard-charts { align-items:start; }
        @container (min-width: 34rem) { .pos-dashboard .pos-sales-cards, .pos-dashboard .pos-detail-cards { grid-template-columns:repeat(2,minmax(0,1fr)); } }
        @container (min-width: 44rem) { .pos-dashboard .pos-sales-cards { grid-template-columns:repeat(3,minmax(0,1fr)); } }
        @container (min-width: 49rem) { .pos-dashboard .pos-dashboard-charts { grid-template-columns:repeat(2,minmax(0,1fr)); } }
        @container (min-width: 58rem) { .pos-dashboard .pos-detail-cards:not(.pos-detail-cards-staff) { grid-template-columns:repeat(4,minmax(0,1fr)); } }
    </style>
    <div class="pos-dashboard">
    @if (!$configured)
        <x-filament::section heading="Dashboard not configured">
            {{ $owner ? 'Set the shop currency and timezone in Shop Settings.' : 'Ask the owner to finish shop setup.' }}
        </x-filament::section>
    @else
        <form method="get" action="{{ \App\Filament\Pages\Dashboard::getUrl() }}" class="pos-filters">
            <label class="grid gap-1"><span>From</span><x-filament::input.wrapper><x-filament::input type="date" name="from" :value="$from" :max="$today" required /></x-filament::input.wrapper></label>
            <label class="grid gap-1"><span>To</span><x-filament::input.wrapper><x-filament::input type="date" name="to" :value="$to" :max="$today" required /></x-filament::input.wrapper></label>
            <input type="hidden" name="trendGroup" value="{{ $trendGroup }}">
            <x-filament::button type="submit">Apply date range</x-filament::button>
            @if ($owner)
                <x-filament::link :href="\App\Filament\Pages\PeriodReports::getUrl(['from'=>$from,'to'=>$to])">Export selected-period PDF</x-filament::link>
            @endif
        </form>
        @if ($invalidRange)
            <x-filament::section heading="Invalid date range">Choose a valid range ending no later than today.</x-filament::section>
        @else
            <p class="fi-section-description">{{ $owner ? 'All shop activity' : 'Your activity only; figures reflect the original records you entered, before owner corrections.' }} · {{ $currency }} minor units for financial totals; actual tender is shown separately.</p>
            <div class="pos-sales-cards">
                @foreach ($kpis['cards'] as $label => $value)
                    <x-filament::section :heading="$label . ' sales'"><p class="pos-kpi-value">{{ $value }}</p></x-filament::section>
                @endforeach
            </div>
            <div class="pos-detail-cards{{ $owner ? '' : ' pos-detail-cards-staff' }}">
                <x-filament::section :heading="$owner ? 'Trading results' : 'My selected-period records'">
                    <p>{{ $owner ? 'Net sales:' : 'My recorded sales:' }} {{ $kpis['periodSales'] }}</p>
                    <p>{{ $owner ? 'Operating expenses:' : 'Expenses I recorded:' }} {{ $kpis['expense'] }}</p>
                    @if ($owner)
                        @if ($kpis['unknown'])
                            <p>Profit estimates incomplete: {{ $kpis['unknown'] }} sale record(s) affected by missing cost. No margin is shown.</p>
                        @else
                            <p>Cost of goods sold: {{ $kpis['cost'] }}</p>
                            <p>Estimated gross profit: {{ $kpis['gross'] }}</p>
                            <p>Estimated net profit: {{ $kpis['net'] }}</p>
                        @endif
                        <x-filament::link :href="\App\Filament\Pages\DailySummary::getUrl(['date'=>$to])">Daily reconciliation</x-filament::link>
                    @else
                        <p>Sales I recorded: {{ $kpis['salesCount'] }}</p>
                        @forelse ($staffCash as $cashCurrency => $value)
                            <p>Net {{ $cashCurrency }} cash movements I recorded: {{ $value }} (not the shop till balance)</p>
                        @empty
                            <p>No cash movements recorded by you in this period.</p>
                        @endforelse
                    @endif
                </x-filament::section>
                @if ($owner)
                    <x-filament::section heading="Cash Audit and supplier balances">
                        <p>Expected {{ $currency }} till cash today: {{ $kpis['currentTill'] ?? 'Not opened' }}</p>
                        <p>Selected range: {{ $cashAudit['closed'] }} closed, {{ $cashAudit['open'] }} not closed, {{ $cashAudit['incomplete'] }} incomplete, {{ $cashAudit['daysWithoutOpening'] }} date(s) with no till opening.</p>
                        @foreach ($cashAudit['totals'] as $code => $audit)
                            <p>{{ $code }} shortages: {{ $audit['short'] }}; overages: {{ $audit['over'] }}.
                            @if ($audit['missing']) {{ $audit['missing'] }} missing count(s). @endif</p>
                        @endforeach
                        @if ($cashAudit['combined'] !== null)
                            <p>Combined {{ $currency }} variance (complete closes only): {{ $cashAudit['combined'] }}. {{ $cashAudit['mismatches'] }} day(s) had differences in at least one currency.</p>
                        @endif
                        @foreach ($cashAudit['days']->reverse()->filter(fn ($row) => $row['status'] !== 'Closed' || collect($row['currencies'])->contains(fn ($amount) => $amount['variance'] !== 0))->take(3) as $day)
                            <p><x-filament::link :href="\App\Filament\Pages\DailySummary::getUrl(['date'=>$day['day'], 'detail'=>'till'])">{{ $day['day'] }}: {{ $day['status'] === 'Closed' ? 'Cash difference' : $day['status'] }}</x-filament::link></p>
                        @endforeach
                        <x-filament::link :href="\App\Filament\Pages\DailySummary::getUrl(['date'=>$to, 'detail'=>'till'])">Open daily Cash Audit for {{ $to }}</x-filament::link>
                        @php
                            $suppliers = \App\Filament\Pages\SupplierBalances::totalsBySupplier();
                        @endphp
                        @php
                            $supplierTotals = [];
                            foreach ($suppliers as $supplierRow) {
                                foreach ($supplierRow['totals'] as $currency => $amount) {
                                    $supplierTotals[$currency] = ($supplierTotals[$currency] ?? \Brick\Math\BigInteger::zero())->plus($amount);
                                }
                            }
                        @endphp
                        @foreach ($supplierTotals as $currency => $total)
                            <p>Unpaid supplier balances: {{ $total }} ({{ $currency === 'legacy shop currency' && count($supplierTotals) === 1 ? 'current' : $currency }})</p>
                        @endforeach
                        @if (!$supplierTotals)<p>Unpaid supplier balances: 0 (current)</p>@endif
                        <x-filament::link :href="\App\Filament\Pages\SupplierBalances::getUrl()">View supplier balances</x-filament::link>
                    </x-filament::section>
                    <x-filament::section heading="Current stock">
                        @if ($kpis['missingValue'] || $kpis['unopened'])
                            <p>Inventory valuation incomplete. Known value only: {{ $kpis['inventory'] }}.</p>
                            @if ($kpis['missingValue'])<p>Missing valuation: {{ implode(', ', $kpis['missingValue']) }}.</p>@endif
                            @if ($kpis['unopened'])<p>{{ $kpis['unopened'] }} active product(s) have no opening count.</p>@endif
                        @else
                            <p>Recorded inventory value: {{ $kpis['inventory'] }}</p>
                        @endif
                        <p>Low-stock items: {{ count($kpis['low']) }}</p>
                        @foreach (array_slice($kpis['low'],0,3) as $row)
                            <p>{{ $row['name'] }}: {{ $row['quantity'] }} recorded, threshold {{ $row['threshold'] }}.</p>
                        @endforeach
                    </x-filament::section>
                    <x-filament::section heading="Reconciliation and changes">
                        <p>Recent stock discrepancies: {{ $kpis['counts']->count() }} (up to 25)</p>
                        @if ($count = $kpis['counts']->first())
                            <p>Latest: {{ $count->product->sku }}, expected {{ $count->expected_quantity }}, counted {{ $count->counted_quantity }}, difference {{ $count->variance_quantity }}. {{ $kpis['adjusted']->contains($count->id) ? 'Linked adjustment posted.' : 'No linked adjustment.' }}</p>
                        @endif
                        <p>Recent changes: {{ $kpis['activity']->count() }} (up to 25)</p>
                        <x-filament::link :href="\App\Filament\Pages\AuditHistory::getUrl()">Open full audit history</x-filament::link>
                    </x-filament::section>
                @else
                    <x-filament::section heading="My stock records">
                        <p>Units I received: {{ $kpis['receiving'] }}</p>
                        <p>Physical counts I recorded: {{ $kpis['counts'] }}</p>
                        <p>Changes I recorded: {{ $kpis['activity'] }}</p>
                    </x-filament::section>
                @endif
            </div>
            @include('filament.pages.partials-sales-trend')
            <div class="pos-dashboard-charts">
                <x-filament::section heading="Declared payment mix">
                    @php
                        $palette=['#b45309','#2563eb','#15803d','#7e22ce','#be123c','#0e7490','#a16207'];
                        $positive=array_filter($kpis['method'],fn ($value)=>$value->isPositive());
                        $positiveTotal=array_sum(array_map(fn ($v)=>(float)(string)$v,$positive));
                        $offset=0.0;
                        $paletteByTender=array_combine(array_keys(\App\Enums\PaymentMethod::options()),$palette);
                    @endphp
                    @if ($positiveTotal > 0)
                        <svg data-chart="tender-doughnut" class="mx-auto h-40 w-40" width="160" height="160" viewBox="0 0 42 42" role="img" aria-label="Positive tender totals shown as a doughnut chart">
                            <circle cx="21" cy="21" r="15.9155" fill="none" stroke="#d1d5db" stroke-width="6" />
                            @foreach ($positive as $method => $value)
                                @php
                                    $pct = (float)(string)$value / $positiveTotal * 100;
                                @endphp
                                <circle cx="21" cy="21" r="15.9155" fill="none" stroke="{{ $paletteByTender[$method] ?? '#64748b' }}" stroke-width="6"
                                    stroke-dasharray="{{ sprintf('%.6F %.6F',$pct,100-$pct) }}" stroke-dashoffset="{{ sprintf('%.6F',-$offset) }}" transform="rotate(-90 21 21)" />
                                @php
                                    $offset += $pct;
                                @endphp
                            @endforeach
                        </svg>
                    @else
                        <p>No positive tender totals to chart.</p>
                    @endif
                    @if (array_filter($kpis['method'],fn ($value)=>$value->isNegative()))
                        <p>The chart only shows positive totals. Net reversals are listed below, not drawn as slices.</p>
                    @endif
                    @if ($tender)
                        <p>Chart uses {{ $currency }} values. Actual tender by recorded currency and channel:</p>
                        @include('filament.pages.native-tender-lines')
                    @endif
                    @foreach ($kpis['method'] as $method => $value)
                        <p><span aria-hidden="true" style="color:{{ $paletteByTender[$method] ?? '#64748b' }}">●</span> {{ \App\Enums\PaymentMethod::options()[$method] ?? $method }}: {{ $value }}</p>
                    @endforeach
                </x-filament::section>
                <x-filament::section heading="Sales by product">
                    @php
                        $plotted=$kpis['product'];
                        uasort($plotted,fn ($a,$b)=>$b['amount']->abs()->compareTo($a['amount']->abs()));
                        $max=$plotted ? (float)(string)reset($plotted)['amount']->abs() : 0;
                    @endphp
                    @forelse (array_slice($plotted,0,8,true) as $productId => $totals)
                        <p>{{ $kpis['names'][$productId] ?? ('Product #'.$productId) }}: {{ $totals['quantity'] }} {{ $owner ? 'net units' : 'recorded units' }}, {{ $totals['amount'] }} {{ $owner ? 'net sales.' : 'recorded sales.' }}</p>
                        <svg aria-hidden="true" data-chart="product-bar" class="mb-2 block w-full" width="100%" height="8" viewBox="0 0 100 8" preserveAspectRatio="none">
                            <rect x="0" y="0" width="{{ sprintf('%.5F',$max ? (float)(string)$totals['amount']->abs() / $max * 100 : 0) }}" height="8" fill="{{ $totals['amount']->isNegative() ? '#be123c' : '#2563eb' }}" />
                        </svg>
                    @empty
                        <p>No sales postings in this period.</p>
                    @endforelse
                    @if (count($plotted)>8)<p>Showing up to eight products by sales magnitude.</p>@endif
                </x-filament::section>
            </div>
        @endif
    @endif
    </div>
</x-filament-panels::page>
