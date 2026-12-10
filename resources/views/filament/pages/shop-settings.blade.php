<x-filament-panels::page>
    <p>Set the shop's currency, local timezone and till name before recording real transactions.</p>
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}
        <x-filament::button type="submit">Save settings</x-filament::button>
    </form>
</x-filament-panels::page>
