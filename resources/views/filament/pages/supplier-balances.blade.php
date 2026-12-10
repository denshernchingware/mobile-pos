<x-filament-panels::page>
    <p>Amounts are in the indicated currency's minor units. This ledger records payments; it does not send money.</p>
    <x-filament::section heading="Balances by supplier">
        @forelse (\App\Filament\Pages\SupplierBalances::totalsBySupplier() as $group)
            <p><a class="underline" href="{{ \App\Filament\Pages\SupplierBalances::getUrl(['supplier'=>$group['supplier']->id]) }}">{{ $group['supplier']->name }}</a>: @foreach ($group['totals'] as $currency => $total) <span>{{ $total }} outstanding ({{ $currency }})</span>@if (!$loop->last), @endif @endforeach</p>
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
                    <p>Total {{ $purchase->invoiceTotalMinor() }} · Paid {{ (int) $purchase->payments_sum_amount_delta_minor }} · Outstanding: {{ $purchase->invoiceTotalMinor() - (int) $purchase->payments_sum_amount_delta_minor }} ({{ $purchase->invoice_currency ?? 'legacy shop currency' }})</p>
                @endif
                @if ($this->invoice)
                    @forelse ($purchase->payments()->orderBy('occurred_at')->orderBy('id')->get() as $payment)
                        <p>{{ $payment->business_date }} · {{ $payment->payment_source }} · {{ $payment->amount_delta_minor }} · {{ $payment->description }} @if ($payment->reverses_id) (reverses #{{ $payment->reverses_id }}) @endif
                            @if ($payment->payment_currency)
                                <br>Actual: {{ $payment->native_amount_delta_minor }} {{ $payment->payment_currency }} via {{ \App\Actions\ManageSupplierBalance::CHANNELS[$payment->payment_channel] }};
                                invoice credit: {{ $payment->amount_delta_minor }} {{ $purchase->invoice_currency ?? 'legacy shop currency' }};
                                frozen USD value: {{ $payment->base_amount_delta_minor }}.
                                @if ($payment->credit_reason) Suggested credit: {{ $payment->suggested_invoice_credit_minor }}. Confirmed difference: {{ $payment->credit_reason }}. @endif
                            @endif
                        </p>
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
