<?php

namespace App\Actions;

use App\Enums\ShopRole;
use App\Models\CashMovement;
use App\Models\ShopSetting;
use App\Models\TillDay;
use App\Models\User;
use App\Support\ShopPostingTime;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PostTillEntry
{
    public const KINDS = ['addition' => 'Cash added', 'withdrawal' => 'Cash withdrawn', 'deposit' => 'Bank deposit'];

    public function __construct(private RecordAuditEvent $audit) {}

    public function handle(User $actor, array $input): TillDay|CashMovement
    {
        if (!$actor->is_active || !in_array($actor->role, [ShopRole::Owner, ShopRole::Shopkeeper], true)) {
            throw new AuthorizationException;
        }
        $data = Validator::make($input, [
            'kind' => ['required', 'in:opening,addition,withdrawal,deposit'],
            'submission_id' => ['required', 'uuid'],
            'local_time' => ['required', 'date_format:Y-m-d H:i'],
            'amount_minor' => ['required', 'integer', 'min:0', 'max:999999999999999'],
            'description' => ['required_unless:kind,opening', 'nullable', 'string', 'max:250'],
        ])->validate();
        $kind = $data['kind'];
        $amount = (int) $data['amount_minor'];
        $description = $data['description'] ?? null;
        if ($kind !== 'opening' && $amount === 0) {
            throw ValidationException::withMessages(['amount_minor' => 'A movement must be greater than zero.']);
        }
        $submission = strtolower($data['submission_id']);

        return DB::transaction(function () use ($actor, $data, $kind, $amount, $description, $submission): TillDay|CashMovement {
            $settings = ShopSetting::query()->lockForUpdate()->findOrFail(ShopSetting::ID);
            $occurred = ShopPostingTime::fromLocal($data['local_time'], $settings);
            $utc = $occurred->utc()->format('Y-m-d H:i:s');
            $day = $occurred->toDateString();
            $common = ['actor_id' => $actor->id, 'submission_id' => $submission,
                'occurred_at' => $utc, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s')];

            $till = TillDay::query()->where('business_date', $day)->lockForUpdate()->first();
            $sameOpening = TillDay::query()->where('submission_id', $submission)->first();
            $sameMovement = CashMovement::query()->where('submission_id', $submission)->first();
            if ($sameOpening || $sameMovement) {
                if ($kind === 'opening' && $sameOpening && $sameOpening->actor_id === $actor->id
                    && $sameOpening->occurred_at === $utc && $sameOpening->opening_amount_minor === $amount) {
                    return $sameOpening;
                }
                $delta = $kind === 'addition' ? $amount : -$amount;
                if ($sameMovement && $sameMovement->kind === $kind && $sameMovement->actor_id === $actor->id
                    && $sameMovement->occurred_at === $utc && $sameMovement->amount_delta_minor === $delta
                    && $sameMovement->description === $description) {
                    return $sameMovement;
                }
                throw ValidationException::withMessages(['kind' => 'This submission already exists with different details.']);
            }

            \App\Support\ClosedBusinessDay::ensureOpen($day);
            if ($kind === 'opening') {
                if ($till) {
                    throw ValidationException::withMessages(['local_time' => 'The till is already opened for this business day.']);
                }
                $till = TillDay::query()->create($common + ['business_date' => $day, 'opening_amount_minor' => $amount]);
                $this->audit->handle($actor, 'till.opened', 'till_day', $till->id, $occurred, $settings->timezone,
                    after: ['opening_amount_minor' => $amount]);

                return $till;
            }

            $till = self::requireOpenTill($day, $utc);
            $delta = $kind === 'addition' ? $amount : -$amount;
            $movement = $till->movements()->create($common + ['kind' => $kind, 'amount_delta_minor' => $delta,
                'description' => $description]);
            $this->audit->handle($actor, 'till.'.$kind, 'cash_movement', $movement->id, $occurred, $settings->timezone,
                after: ['till_day_id' => $till->id, 'amount_delta_minor' => $delta, 'description' => $description]);

            return $movement;
        }, 3);
    }

    public static function requireOpenTill(string $day, string $utc): TillDay
    {
        $till = TillDay::query()->where('business_date', $day)->lockForUpdate()->first();
        if (!$till || $till->occurred_at > $utc) {
            throw ValidationException::withMessages(['local_time' => 'Open the till for this business day before recording cash movements.']);
        }

        return $till;
    }
}
