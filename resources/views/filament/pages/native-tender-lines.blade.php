@foreach ($tender as $tenderCurrency => $channels)
    @foreach ($channels as $channel => $amount)
        @if ($tenderCurrency === 'Legacy tender not recorded')
            <p>{{ $tenderCurrency }} / {{ \App\Enums\PaymentMethod::options()[$channel] ?? $channel }}: {{ $amount['base'] }} {{ $currency }} recorded value.</p>
        @else
            <p>{{ $tenderCurrency }} / {{ \App\Enums\PaymentMethod::options()[$channel] ?? $channel }}: {{ $amount['native'] }} native; {{ $amount['base'] }} {{ $currency }} recorded value.</p>
        @endif
    @endforeach
@endforeach
