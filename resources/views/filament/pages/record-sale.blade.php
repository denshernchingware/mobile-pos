<x-filament-panels::page>
    <p>Record a sale that already happened and its declared payment method. This does not process a payment.</p>
    @if ($receiptSaleId)
        <x-filament::link :href="route('pos.sales.receipt', $receiptSaleId)">Download receipt for SALE-{{ $receiptSaleId }}</x-filament::link>
    @endif
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}
        <x-filament::button type="submit">Record sale</x-filament::button>
    </form>
</x-filament-panels::page>
