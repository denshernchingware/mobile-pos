<x-filament-panels::page>
    <p>Enter the cash you actually counted. Posting the close locks that business day. A discrepancy is a reason to investigate, not proof of loss.</p>
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}
        <x-filament::button type="submit" wire:confirm="Post this count and lock the selected shop day?">Post daily close</x-filament::button>
    </form>
    <x-filament::section>
        <x-slot name="heading">Recent closes (minor units)</x-slot>
        @forelse ($recent as $till)
            <p>{{ $till->business_date }}: expected {{ $till->close->expected_amount_minor }}, counted {{ $till->close->counted_amount_minor }}, difference {{ $till->close->variance_minor }}.</p>
        @empty
            <p>No closes posted.</p>
        @endforelse
    </x-filament::section>
</x-filament-panels::page>
