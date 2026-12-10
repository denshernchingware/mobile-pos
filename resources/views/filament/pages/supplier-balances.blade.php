<x-filament-panels::page>
    <p>Amounts are in shop currency minor units. This ledger records payments; it does not send money.</p>
    <x-filament::section heading="Balances by supplier">
        @forelse (\App\Filament\Pages\SupplierBalances::totalsBySupplier() as $group)
            <p><a class="underline" href="{{ \App\Filament\Pages\SupplierBalances::getUrl(['supplier'=>$group['supplier']->id]) }}">{{ $group['supplier']->name }}</a>: {{ $group['outstanding'] }} outstanding</p>
        @empty
            <p>No active purchases.</p>
        @endforelse
        @if ($this->supplier || $this->invoice)
            <a class="underline" href="{{ \App\Filament\Pages\SupplierBalances::getUrl() }}">Show all suppliers and invoices</a>
        @endif
    </x-filament::section>
    <x-filament::section heading="Invoices and payment history">
        <p>Latest 50 matching invoices. Choose an invoice to see its payment entries.</p>
        @forelse ($this->invoices() as $purchase)
            <article class="mt-3" wire:key="payable-{{ $purchase->id }}">
                <strong><a class="underline" href="{{ \App\Filament\Pages\SupplierBalances::getUrl(['supplier'=>$purchase->supplier_id,'invoice'=>$purchase->id]) }}">{{ $purchase->supplier->name }} / {{ $purchase->reference }}</a></strong>
                @if ($purchase->voidRecord)
                    <p>Voided: {{ $purchase->voidRecord->reason }}</p>
                @else
                    <p>Total {{ $purchase->total_minor }} · Paid {{ (int) $purchase->payments_sum_amount_delta_minor }} · Outstanding: {{ $purchase->total_minor - (int) $purchase->payments_sum_amount_delta_minor }}</p>
                @endif
                @if ($this->invoice)
                    @forelse ($purchase->payments()->orderBy('occurred_at')->orderBy('id')->get() as $payment)
                        <p>{{ $payment->business_date }} · {{ $payment->payment_source }} · {{ $payment->amount_delta_minor }} · {{ $payment->description }} @if ($payment->reverses_id) (reverses #{{ $payment->reverses_id }}) @endif</p>
                    @empty
                        <p>No payments recorded.</p>
                    @endforelse
                @endif
            </article>
        @empty
            <p>No invoices for this selection.</p>
        @endforelse
    </x-filament::section>
    <x-filament::section heading="Post a supplier ledger entry">
        <p class="mb-3">To correct a payment, reverse the original and record the correct payment. To correct a purchase, first reverse linked receipts and payments, void it here, then record a linked replacement under <a class="underline" href="{{ \App\Filament\Pages\SupplierPurchases::getUrl() }}">Supplier Purchases</a>.</p>
        <form wire:submit="save" class="space-y-3">
            {{ $this->form }}
            <x-filament::button type="submit">Post entry</x-filament::button>
        </form>
    </x-filament::section>
</x-filament-panels::page>
