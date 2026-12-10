<x-filament-panels::page>
    <p>Enter the actual starting count once per product. Posted opening records cannot be overwritten.</p>
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}
        <x-filament::button type="submit">Post opening stock</x-filament::button>
    </form>
</x-filament-panels::page>
