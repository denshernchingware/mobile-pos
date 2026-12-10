<x-filament-panels::page>
    <p>Record what you counted. The system keeps the quantity expected at the count time as a snapshot. Recording a count does not change stock.</p>
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}
        <x-filament::button type="submit">Record physical count</x-filament::button>
    </form>
    <x-filament::section>
        <x-slot name="heading">Recent counts and discrepancies</x-slot>
        @forelse ($recentCounts as $count)
            <p>{{ $count->product->name }} ({{ $count->product->sku }}), {{ $count->business_date }}: expected {{ $count->expected_quantity }}, counted {{ $count->counted_quantity }}, difference {{ $count->variance_quantity }}. Recorded by {{ $count->actor->name }}.</p>
        @empty
            <p>No counts recorded.</p>
        @endforelse
    </x-filament::section>
</x-filament-panels::page>
