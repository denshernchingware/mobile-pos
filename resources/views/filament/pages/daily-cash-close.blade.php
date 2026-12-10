<x-filament-panels::page>
    <p>Enter the cash you actually counted. Posting the close locks that business day. A discrepancy is a reason to investigate, not proof of loss.</p>
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}
        <x-filament::button type="submit" wire:confirm="Post this count and lock the selected shop day?">Post daily close</x-filament::button>
    </form>
    <x-filament::section>
        <x-slot name="heading">Recent closes (minor units)</x-slot>
        @forelse ($recent as $till)
            <div>
                <p>{{ $till->business_date }}: expected {{ $till->close->expected_amount_minor }}, counted {{ $till->close->counted_amount_minor }}, difference {{ $till->close->variance_minor }}{{ $till->close->counted_zwg_minor !== null ? ' USD' : '' }}.</p>
                @if ($till->close->counted_zwg_minor !== null)
                    <p>ZiG: expected {{ $till->close->expected_zwg_minor }}, counted {{ $till->close->counted_zwg_minor }}, difference {{ $till->close->variance_zwg_minor }} ZWG.</p>
                    <p>Combined difference: {{ $till->close->combined_base_variance_minor }} USD minor units at the saved rate (1 USD = {{ $till->close->exchange_rate_snapshot['quote_per_base'] }} ZWG).</p>
                @endif
            </div>
        @empty
            <p>No closes posted.</p>
        @endforelse
    </x-filament::section>
</x-filament-panels::page>
