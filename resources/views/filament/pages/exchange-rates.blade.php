<x-filament-panels::page>
    <x-filament::section heading="Publish a dated rate">
        <p class="mb-4">Enter how many ZiG (ZWG) equal 1 USD. A rate applies from its effective shop date until the next dated rate. To revise a rate, enter the same effective date and a reason. Revisions keep the previous versions.</p>
        <form wire:submit="save" class="space-y-6">
            {{ $this->form }}
            <x-filament::button type="submit">Publish rate</x-filament::button>
        </form>
    </x-filament::section>

    <x-filament::section heading="Recent rate versions">
        <ul class="space-y-2">
            @forelse ($this->recentRates() as $rate)
                <li>{{ $rate->effective_date }}: 1 USD = {{ $rate->quote_per_base }} ZWG (version {{ $rate->version }})</li>
            @empty
                <li>No rates have been published.</li>
            @endforelse
        </ul>
    </x-filament::section>
</x-filament-panels::page>
