<x-filament-panels::page>
    <div class="space-y-4">
        @forelse ($events as $event)
            <x-filament::section>
                <x-slot name="heading">{{ $event->action }} ({{ $event->subject_type }} #{{ $event->subject_id }})</x-slot>
                <p>By {{ $event->actor->name }} · Occurred {{ $event->occurred_at->format('Y-m-d H:i:s') }} UTC · Recorded {{ $event->recorded_at->format('Y-m-d H:i:s') }} UTC</p>
                <p>Shop date: {{ $event->business_date ?? 'Not set' }}</p>
                @if ($event->reason)<p>Reason: {{ $event->reason }}</p>@endif
                @foreach (['Before' => $event->before, 'After' => $event->after] as $label => $values)
                    @if ($values)
                        <p class="mt-2 font-medium">{{ $label }}</p>
                        @foreach ($values as $key => $value)
                            <p>{{ $key }}: {{ is_scalar($value) ? $value : ($value === null ? 'Not set' : json_encode($value)) }}</p>
                        @endforeach
                    @endif
                @endforeach
            </x-filament::section>
        @empty
            <p>No activity recorded yet.</p>
        @endforelse
        {{ $events->links() }}
    </div>
</x-filament-panels::page>
