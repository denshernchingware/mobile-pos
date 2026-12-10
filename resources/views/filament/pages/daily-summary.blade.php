<x-filament-panels::page>
    @if (!$configured)
        <p>Set the shop currency and timezone in Shop Settings to see the daily summary.</p>
    @else
        <form method="get" action="{{ \App\Filament\Pages\DailySummary::getUrl() }}" class="flex items-end gap-3">
            <label class="grid gap-1">
                <span>Shop business date</span>
                <x-filament::input.wrapper><x-filament::input type="date" name="date" :value="$date" required /></x-filament::input.wrapper>
            </label>
            <x-filament::button type="submit">Show date</x-filament::button>
        </form>
        @if ($invalidDate)
            <p>Choose a valid shop business date.</p>
        @elseif ($summary)
            <p>Amounts are in {{ $currency }} minor units. Sales and expenses include signed reversals posted on the selected date.</p>
            <div class="grid gap-4 md:grid-cols-3">
                <x-filament::section>
                    <x-slot name="heading">Net sales</x-slot>
                    <p>{{ $summary['sales'] }}</p>
                    <x-filament::link :href="\App\Filament\Pages\DailySummary::getUrl(['date' => $date, 'detail' => 'sales'])">View sales detail</x-filament::link>
                </x-filament::section>
                <x-filament::section>
                    <x-slot name="heading">Net operating expenses</x-slot>
                    <p>{{ $summary['expenses'] }}</p>
                    <x-filament::link :href="\App\Filament\Pages\DailySummary::getUrl(['date' => $date, 'detail' => 'expenses'])">View expense detail</x-filament::link>
                </x-filament::section>
                <x-filament::section>
                    <x-slot name="heading">Till reconciliation</x-slot>
                    <p>Expected cash: {{ $summary['expected'] ?? 'Not opened' }}</p>
                    <p>Counted cash: {{ $summary['counted'] ?? 'Not closed' }}</p>
                    <p>Variance: {{ $summary['variance'] ?? 'Not available' }}</p>
                    <x-filament::link :href="\App\Filament\Pages\DailySummary::getUrl(['date' => $date, 'detail' => 'till'])">View till detail</x-filament::link>
                </x-filament::section>
            </div>
            @if ($detail)
                <x-filament::section>
                    <x-slot name="heading">{{ ucfirst($detail) }} detail for {{ $date }}</x-slot>
                    @if ($detail === 'till' && $till)
                        <p>Opening count #{{ $till->id }}: {{ $summary['open'] }}</p>
                        @if ($till->close)
                            <p>Saved close #{{ $till->close->id }}: expected {{ $summary['expected'] }}, counted {{ $summary['counted'] }}, variance {{ $summary['variance'] }}.</p>
                        @endif
                    @endif
                    @if ($records)
                        @forelse ($records as $record)
                            @if ($detail === 'sales')
                                <x-filament::link :href="route('pos.sales.receipt', $record->id)">Download {{ $record->reference }} receipt</x-filament::link>
                                <p>{{ $record->reference }} · {{ str_replace('_', ' ', $record->payment_method->value) }} · {{ $record->total_minor }} · user #{{ $record->actor_id }}</p>
                            @elseif ($detail === 'expenses')
                                <p>Expense #{{ $record->id }} · {{ $record->description }} · {{ $record->amount_minor }} · user #{{ $record->actor_id }}</p>
                            @else
                                <p>Movement #{{ $record->id }} · {{ $record->kind }} · {{ $record->amount_delta_minor }} · {{ $record->description }}</p>
                            @endif
                        @empty
                            <p>No {{ $detail === 'till' ? 'movements' : 'postings' }} for this date.</p>
                        @endforelse
                        {{ $records->links() }}
                    @elseif ($detail === 'till')
                        <p>No till opened for this date.</p>
                    @endif
                    @if ($reversals)
                        @foreach ($reversals as $reversal)
                            <p>Reversal #{{ $reversal->id }} of #{{ $reversal->original_id }} · -{{ $reversal->total_minor }} · {{ $reversal->reason }}</p>
                        @endforeach
                        {{ $reversals->links() }}
                    @endif
                </x-filament::section>
            @endif
        @endif
    @endif
</x-filament-panels::page>
