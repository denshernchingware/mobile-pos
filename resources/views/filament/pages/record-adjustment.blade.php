<x-filament-panels::page>
    <p>Post a separate correction with a reason. The original count or movement remains in history. Closed days stay unchanged.</p>
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}
        <x-filament::button type="submit" wire:confirm="Post this correction without editing the original?">Post adjustment</x-filament::button>
    </form>
    <x-filament::section>
        <x-slot name="heading">Recent manual cash movement IDs</x-slot>
        @forelse ($recentMovements as $movement)
            <p>#{{ $movement->id }}: {{ $movement->kind }}, {{ $movement->amount_delta_minor }} minor units, {{ $movement->occurred_at }} UTC. {{ $movement->description }}</p>
        @empty
            <p>No manual cash movements recorded.</p>
        @endforelse
    </x-filament::section>
</x-filament-panels::page>
