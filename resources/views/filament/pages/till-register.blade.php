<x-filament-panels::page>
    <p>Record the opening cash count before entering cash sales or till movements.</p>
    @if ($till)
        <p>Expected cash for {{ $today }}: {{ number_format($till->expectedMinor()) }} {{ $currency }} minor units.</p>
    @else
        <p>No opening cash count recorded for the current shop day.</p>
    @endif
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}
        <x-filament::button type="submit">Post till entry</x-filament::button>
    </form>
</x-filament-panels::page>
