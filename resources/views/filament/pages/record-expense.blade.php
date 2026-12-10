<x-filament-panels::page>
    <p>Record an operating expense already paid. Choose the till only if the payment came from till cash.</p>
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}
        <x-filament::button type="submit">Record expense</x-filament::button>
    </form>
</x-filament-panels::page>
