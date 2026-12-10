<x-filament-panels::page>
    <x-filament::section heading="Add a supplier">
        <form wire:submit="addSupplier" class="space-y-3">
            <label for="supplier-name">Supplier name</label>
            <x-filament::input.wrapper><x-filament::input id="supplier-name" wire:model="supplierName" maxlength="120" required /></x-filament::input.wrapper>
            @error('supplierName') <p class="text-danger-600">{{ $message }}</p> @enderror
            <x-filament::button type="submit">Add supplier</x-filament::button>
        </form>
    </x-filament::section>
    <x-filament::section heading="Record a purchase">
        <p class="mb-3">Recording a purchase does not add stock or record a payment. Link deliveries from <a class="underline" href="{{ \App\Filament\Pages\ReceiveStock::getUrl() }}">Receive Stock</a>.</p>
        <form wire:submit="save" class="space-y-3">
            {{ $this->form }}
            <x-filament::button type="submit">Record purchase</x-filament::button>
        </form>
    </x-filament::section>
    <x-filament::section heading="Recent purchases">
        <div class="space-y-4">
        @forelse ($this->recentPurchases() as $purchase)
            <article wire:key="purchase-{{ $purchase->id }}">
                <strong>{{ $purchase->supplier->name }} / {{ $purchase->reference }}</strong>
                @if ($purchase->voidRecord) <p>Voided: {{ $purchase->voidRecord->reason }}</p> @endif
                @if ($purchase->replaces_purchase_id) <p>Replacement for purchase #{{ $purchase->replaces_purchase_id }}</p> @endif
                <p>{{ $purchase->business_date }} · Total {{ $purchase->invoiceTotalMinor() }} {{ $purchase->invoice_currency ?? 'legacy shop currency' }} minor units
                    @if ($purchase->invoice_currency === 'ZWG') (frozen USD value {{ $purchase->total_minor }} minor units) @endif</p>
                @foreach ($purchase->lines as $line)
                    <p>{{ $line->product->name }}: {{ $purchase->receivedQuantity($line->product_id) }} of {{ $line->quantity }} received at {{ $line->native_unit_cost_minor ?? $line->unit_cost_minor }} minor units ordered per unit</p>
                @endforeach
            </article>
        @empty
            <p>No purchases recorded.</p>
        @endforelse
        </div>
    </x-filament::section>
</x-filament-panels::page>
