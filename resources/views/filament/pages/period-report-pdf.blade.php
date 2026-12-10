<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Shop period report</title>
<style>
body { font: 10pt "DejaVu Sans",sans-serif; color:#182235; margin:22pt; }
h1 { font-size:22pt; margin-bottom:5pt; } h2 { font-size:14pt; margin:16pt 0 4pt; }
table { border-collapse:collapse; width:100%; margin:7pt 0; }
thead { display:table-header-group; } tr { page-break-inside:avoid; }
td,th { text-align:left; padding:5pt; border-bottom:1px solid #d5dde5; }
th { background:#edf1f6; } p { margin:4pt 0; }
.note { color:#475569; font-size:9pt; }
.warning { background:#fff3d6; padding:6pt; }
</style></head><body>
<h1>Shop period report</h1>
<p>{{ $settings->till_label }} | {{ $from }} through {{ $to }}</p>
<p class="note">Shop timezone: {{ $settings->timezone }}. Financial totals use {{ $settings->currency }} minor units; original tender and cash counts are shown in their own currencies.</p>

@if (in_array('sales', $sections, true))
<h2>Sales and payment mix</h2>
<p>Net sales: {{ $kpis['periodSales'] }}</p>
<p class="note">Reversals affect the business date on which they were posted. Payment methods are declared. Frozen posting values are not recalculated.</p>
@if ($tender)
<h3>Native tender by currency and channel</h3>
@include('filament.pages.native-tender-lines', ['currency'=>$settings->currency])
@endif
<table><thead><tr><th>Payment method</th><th>Net sales</th></tr></thead><tbody>
@forelse ($kpis['method'] as $method => $amount)
<tr><td>{{ \App\Enums\PaymentMethod::options()[$method] ?? $method }}</td><td>{{ $amount }}</td></tr>
@empty <tr><td colspan="2">No sales postings in this period.</td></tr> @endforelse
</tbody></table>
<table><thead><tr><th>Product</th><th>Net units</th><th>Net sales</th></tr></thead><tbody>
@foreach ($kpis['product'] as $id => $item)
<tr><td>{{ $kpis['names'][$id] ?? ('Product #'.$id) }}</td><td>{{ $item['quantity'] }}</td><td>{{ $item['amount'] }}</td></tr>
@endforeach
</tbody></table>
@endif

@if (in_array('profit', $sections, true))
<h2>Expenses and estimated profit</h2>
<p>Operating expenses: {{ $kpis['expense'] }}</p>
@if ($kpis['unknown'])
<p class="warning">Profit estimates incomplete: {{ $kpis['unknown'] }} affected sale record(s) lack costs. No profit totals are shown.</p>
@else
<p>Cost of goods sold: {{ $kpis['cost'] }}</p>
<p>Estimated gross profit: {{ $kpis['gross'] }}</p>
<p>Estimated net profit: {{ $kpis['net'] }}</p>
@endif
@endif

@if (in_array('cash', $sections, true))
<h2>Till reconciliation</h2>
<p class="note">Closed days use the saved close snapshot and each day's original rate. A combined zero does not mean each currency balanced. Expected cash is provisional until the day is closed.</p>
<p>{{ $cashAudit['closed'] }} closed; {{ $cashAudit['open'] }} not closed; {{ $cashAudit['incomplete'] }} incomplete; {{ $cashAudit['daysWithoutOpening'] }} date(s) without a till opening.</p>
@foreach ($cashAudit['totals'] as $code=>$audit)
<p>{{ $code }} shortages: {{ $audit['short'] }}; overages: {{ $audit['over'] }}; missing counts: {{ $audit['missing'] }}.</p>
@endforeach
@if ($cashAudit['combined'] !== null)
<p>Combined {{ $settings->currency }} variance (complete closes only): {{ $cashAudit['combined'] }}. {{ $cashAudit['mismatches'] }} day(s) with native differences.</p>
@endif
<table><thead><tr><th>Date / state</th><th>Currency</th><th>Expected cash</th><th>Counted cash</th><th>Variance</th></tr></thead><tbody>
@forelse ($cashAudit['days'] as $day)
    @foreach ($day['currencies'] as $code=>$amounts)
    <tr><td>{{ $day['day'] }} / {{ $day['status'] }}</td><td>{{ $code }}</td><td>{{ $amounts['expected'] }}</td><td>{{ $amounts['counted'] ?? 'Missing' }}</td><td>{{ $amounts['variance'] ?? 'Not available' }}</td></tr>
    @endforeach
    @if ($day['quote'] !== null)
    <tr><td colspan="5">Saved close rate: 1 USD = {{ $day['quote'] }} ZWG. Combined {{ $settings->currency }} difference: {{ $day['combined'] ?? 'Not available' }}.</td></tr>
    @endif
@empty <tr><td colspan="5">No tills opened in this period.</td></tr> @endforelse
</tbody></table>
@endif

@if (in_array('stock', $sections, true))
<h2>Physical stock discrepancies</h2>
<p class="note">Most recent 25 discrepancies in the selected period. Values reflect the recorded count, not today's inventory.</p>
<table><thead><tr><th>Date</th><th>Product</th><th>Expected</th><th>Counted</th><th>Variance</th><th>Confirmed adjustment</th></tr></thead><tbody>
@forelse ($kpis['counts'] as $count)
<tr><td>{{ $count->business_date }}</td><td>{{ $count->product->name }}</td><td>{{ $count->expected_quantity }}</td>
<td>{{ $count->counted_quantity }}</td><td>{{ $count->variance_quantity }}</td><td>{{ $kpis['adjusted']->contains($count->id) ? 'Recorded' : 'Not recorded' }}</td></tr>
@empty <tr><td colspan="6">No discrepancies recorded in this period.</td></tr> @endforelse
</tbody></table>
@endif
</body></html>
