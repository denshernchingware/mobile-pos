<?php

namespace App\Actions;

use App\Enums\ShopRole;
use App\Models\InventoryMovement;
use App\Models\OperatingExpense;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\TillClose;
use App\Models\User;
use App\Support\ClosedBusinessDay;
use App\Support\ShopPostingTime;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PostTillClose
{
    public function __construct(private RecordAuditEvent $audit) {}

    public function handle(User $actor, array $input): TillClose
    {
        if (!$actor->is_active || !in_array($actor->role, [ShopRole::Owner, ShopRole::Shopkeeper], true)) {
            throw new AuthorizationException;
        }

        $data = Validator::make($input, [
            'counted_amount_minor' => ['required', 'integer', 'min:0', 'max:999999999999999'],
            'local_time' => ['required', 'date_format:Y-m-d H:i'],
            'submission_id' => ['required', 'uuid'],
        ])->validate();

        return DB::transaction(function () use ($actor, $data): TillClose {
            $settings = ShopSetting::query()->lockForUpdate()->findOrFail(ShopSetting::ID);
            $occurred = ShopPostingTime::fromLocal($data['local_time'], $settings);
            $utc = $occurred->utc()->format('Y-m-d H:i:s');
            $day = $occurred->toDateString();
            $counted = (int) $data['counted_amount_minor'];
            $submission = strtolower($data['submission_id']);

            if ($existing = TillClose::query()->where('submission_id', $submission)->first()) {
                if ($existing->actor_id === $actor->id && $existing->occurred_at === $utc && $existing->counted_amount_minor === $counted) {
                    return $existing;
                }
                throw ValidationException::withMessages(['counted_amount_minor' => 'This close submission has different details from the saved close.']);
            }

            ClosedBusinessDay::ensureOpen($day);
            $till = PostTillEntry::requireOpenTill($day, $utc);
            if ($till->movements()->where('occurred_at', '>', $utc)->exists()
                || Sale::query()->where('business_date', $day)->where('occurred_at', '>', $utc)->exists()
                || OperatingExpense::query()->where('business_date', $day)->where('occurred_at', '>', $utc)->exists()
                || \App\Models\StockCount::query()->where('business_date', $day)->where('occurred_at', '>', $utc)->exists()
                || InventoryMovement::query()->where('business_date', $day)->where('occurred_at', '>', $utc)->exists()) {
                throw ValidationException::withMessages(['local_time' => 'Closing time cannot precede transactions already posted for this day.']);
            }

            $expected = $till->expectedMinor();
            $close = TillClose::query()->create([
                'till_day_id' => $till->id, 'actor_id' => $actor->id, 'submission_id' => $submission,
                'counted_amount_minor' => $counted, 'expected_amount_minor' => $expected, 'variance_minor' => $counted - $expected,
                'occurred_at' => $utc, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s'),
            ]);

            $this->audit->handle($actor, 'till.closed', 'till_close', $close->id, $occurred, $settings->timezone,
                after: $close->only(['till_day_id', 'counted_amount_minor', 'expected_amount_minor', 'variance_minor']));

            return $close;
        }, 3);
    }
}
