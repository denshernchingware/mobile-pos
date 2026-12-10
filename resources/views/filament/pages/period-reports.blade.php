<x-filament-panels::page>
    @if (!$configured)
        <p>Set the shop currency and timezone before exporting a report.</p>
    @else
        <x-filament::section heading="Download a selected-period report">
            <p class="mb-4">Choose up to 366 calendar days in the shop timezone. Only selected sections appear in the PDF.</p>
            <form method="get" action="{{ route('pos.reports.period') }}" class="space-y-4">
                <div class="grid gap-2 md:grid-cols-2">
                    <label>From <x-filament::input.wrapper><x-filament::input name="from" type="date" :value="$dateFrom" :max="$today" required /></x-filament::input.wrapper></label>
                    <label>Through <x-filament::input.wrapper><x-filament::input name="to" type="date" :value="$dateTo" :max="$today" required /></x-filament::input.wrapper></label>
                </div>
                <fieldset class="space-y-2">
                    <legend>Include sections</legend>
                    @foreach ($sections as $key => $label)
                        <label class="block"><input type="checkbox" name="sections[]" value="{{ $key }}" checked> {{ $label }}</label>
                    @endforeach
                </fieldset>
                <x-filament::button type="submit">Download report PDF</x-filament::button>
            </form>
        </x-filament::section>
    @endif
</x-filament-panels::page>
