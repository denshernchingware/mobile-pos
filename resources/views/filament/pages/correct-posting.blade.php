<x-filament-panels::page>
    <p>Use the original record ID from the activity history. The reversal and any replacement post separately on the selected open business day. Closed snapshots remain unchanged.</p>
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}
        <x-filament::button type="submit" wire:confirm="Reverse this posting and apply the replacement if entered?">Post correction</x-filament::button>
    </form>
</x-filament-panels::page>
