<div class="space-y-2">
<x-filament::button type="button" wire:click="previewTender">Get current ZiG quote</x-filament::button>
@if ($tenderPreview)
    @php
        $major = static fn (int $minor): string => intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    @endphp
    <div role="status">
        <p>USD subtotal: {{ $major($tenderPreview['base_total_minor']) }} USD</p>
        <p>Rate for {{ $tenderPreview['business_date'] }}: 1 USD = {{ $tenderPreview['exchange_rate_snapshot']['quote_per_base'] }} ZiG (version {{ $tenderPreview['exchange_rate_snapshot']['version'] }}, effective {{ $tenderPreview['exchange_rate_snapshot']['effective_date'] }}).</p>
        <p><strong>ZiG due: {{ $major($tenderPreview['native_tender_minor']) }} ZWG</strong> ({{ $tenderPreview['native_tender_minor'] }} minor units)</p>
    </div>
@else
    <p>Get a new quote after changing the sale inputs, then confirm the amount received.</p>
@endif
</div>
