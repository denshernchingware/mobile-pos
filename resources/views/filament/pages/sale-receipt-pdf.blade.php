<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>{{ $sale->reference }}</title>
<style>
body { font: 11pt "DejaVu Sans", sans-serif; color: #182235; margin: 30pt; }
h1 { font-size: 23pt; margin-bottom: 4pt; }
h2 { font-size: 15pt; }
table { width: 100%; border-collapse: collapse; margin-top: 14pt; }
th,td { padding: 7pt 5pt; border-bottom: 1px solid #ccd4dc; vertical-align: top; }
th { background: #edf1f6; text-align: left; }
td.num,th.num { text-align: right; white-space: nowrap; }
tfooter td { font-weight: bold; }
.note { font-size: 10pt; color: #475569; }
.reversed { padding: 9pt; background: #fff3d6; font-weight: bold; }
</style></head><body>
<h1>Sales receipt</h1>
<h2>{{ $label }}</h2>
<p>Reference: {{ $sale->reference }}<br>
Sale time: {{ $localDateTime }}<br>
Declared payment method: {{ $method }}</p>
@if ($reversal)
<p class="reversed">REVERSED. This is the original sale record.
@if ($reversal->replacement_id) Replacement: SALE-{{ $reversal->replacement_id }}. @endif
</p>
@endif
@if ($sale->tender_currency)
<p>Recorded tender: {{ $sale->native_tender_minor }} {{ $sale->tender_currency }} minor units.
@if ($sale->tender_currency === 'ZWG') Saved exchange rate: 1 USD = {{ $sale->exchange_rate_snapshot['quote_per_base'] }} ZWG. @endif
</p>
@endif
<p class="note">Item prices and total below are in {{ $currency }} minor units. Payment method is recorded, not processed by this app.</p>
<table>
<thead><tr><th>Item</th><th class="num">Qty</th><th class="num">Unit price</th><th class="num">Line total</th></tr></thead>
<tbody>
@foreach ($sale->lines as $line)
<tr><td>{{ $line->product_label ?? ('Product #'.$line->product_id) }}</td><td class="num">{{ $line->quantity }}</td>
<td class="num">{{ $line->unit_price_minor }}</td><td class="num">{{ $line->total_minor }}</td></tr>
@endforeach
</tbody>
<tfoot><tr><td colspan="3"><strong>Total</strong></td><td class="num"><strong>{{ $sale->total_minor }}</strong></td></tr></tfoot>
</table></body></html>
