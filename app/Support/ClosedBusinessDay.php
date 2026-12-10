<?php

namespace App\Support;

use App\Models\TillClose;
use Illuminate\Validation\ValidationException;

final class ClosedBusinessDay
{
    // Call after the idempotency check and under the same settings lock as closing.
    public static function ensureOpen(string $day, string $field = 'local_time'): void
    {
        if (TillClose::query()->join('till_days', 'till_days.id', '=', 'till_closes.till_day_id')->where('business_date', $day)->exists()) {
            throw ValidationException::withMessages([$field => 'This shop day is closed; a posted close cannot be changed.']);
        }
    }
}
