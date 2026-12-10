<?php

namespace App\Actions;

use App\Models\AuditEvent;
use App\Models\User;
use App\Support\ShopBusinessDate;
use Carbon\CarbonImmutable;
use DateTimeInterface;

final class RecordAuditEvent
{
    // Supply only explicitly selected business fields, never full model arrays or request data.
    public function handle(
        User $actor, string $action, string $subjectType, string|int $subjectId,
        DateTimeInterface $occurredAt, ?string $timezone,
        ?array $before = null, ?array $after = null, ?string $reason = null,
    ): AuditEvent {
        return AuditEvent::query()->create([
            'actor_id' => $actor->getKey(),
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => (string) $subjectId,
            'business_date' => $timezone ? ShopBusinessDate::forInstant($occurredAt, $timezone) : null,
            'occurred_at' => CarbonImmutable::instance($occurredAt)->utc()->format('Y-m-d H:i:s'),
            'recorded_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
            'before' => $before,
            'after' => $after,
            'reason' => $reason,
        ]);
    }
}
