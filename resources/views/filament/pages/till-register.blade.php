<x-filament-panels::page>
    <p>Record the opening cash count before entering cash sales or till movements.</p>
    @if ($nativeCash)
        <style>
            .pos-cash-drawers { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr)); gap: 1rem; margin-block: 1rem; }
            .pos-cash-drawers .pos-cash-expected { font-size: 1.5rem; font-weight: 650; font-variant-numeric: tabular-nums; }
            .pos-cash-drawers dl { display: grid; grid-template-columns: minmax(0,1fr) auto; gap: .25rem 1rem; }
        </style>
        <p>Physical cash only. Business date: {{ $today ?? 'Not configured' }}.</p>
        <div class="pos-cash-drawers">
            @foreach ($drawers as $code=>$drawer)
                @php($money = fn ($amount) => $amount === null ? 'Not recorded' : \Brick\Math\BigDecimal::ofUnscaledValue((string) $amount, 2).' '.$code)
                <x-filament::section :heading="$drawer['label']">
                    <p>Expected physical cash</p>
                    <p class="pos-cash-expected">{{ $drawer['expected'] === null ? 'No opening count' : $money($drawer['expected']) }}</p>
                    <dl>
                        <dt>Opening count</dt><dd>{{ $money($drawer['open']) }}</dd>
                        <dt>Cash in</dt><dd>{{ $money($drawer['in']) }}</dd>
                        <dt>Cash out</dt><dd>{{ $money($drawer['out']) }}</dd>
                    </dl>
                </x-filament::section>
            @endforeach
        </div>
    @elseif ($till)
        <p>Expected cash for {{ $today }}: {{ number_format($till->expectedMinor()) }} {{ $currency }} minor units.</p>
        @if ($till->tracksZwg())
            <p>Expected ZiG cash: {{ $till->expectedFor(\App\Enums\PostingCurrency::ZWG) }} ZWG minor units.</p>
        @endif
    @else
        <p>No opening cash count recorded for the current shop day.</p>
    @endif
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}
        <x-filament::button type="submit">Post till entry</x-filament::button>
    </form>
</x-filament-panels::page>
