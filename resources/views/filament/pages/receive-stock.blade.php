<x-filament-panels::page>
    <p>Record goods received and their actual unit costs. This does not record a supplier payment.</p>
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}
        <x-filament::button type="submit">Post stock receipt</x-filament::button>
    </form>
</x-filament-panels::page>
