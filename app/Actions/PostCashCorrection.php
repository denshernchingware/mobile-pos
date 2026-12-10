<?php

namespace App\Actions;

use App\Models\CashCorrection;
use App\Models\CashMovement;
use App\Models\ShopSetting;
use App\Models\User;
use App\Support\ClosedBusinessDay;
use App\Support\ShopPostingTime;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PostCashCorrection
{
    public function __construct(private RecordAuditEvent $audit) {}

    public function handle(User $actor, array $input): CashCorrection
    {
        if (!$actor->isOwner()) {
            throw new AuthorizationException;
        }

        $data = Validator::make($input, [
            'original_movement_id' => ['required', 'integer', 'exists:cash_movements,id'],
            'correct_amount_minor' => ['required', 'integer', 'min:0', 'max:999999999999999'],
            'submission_id' => ['required', 'uuid'],
            'local_time' => ['required', 'date_format:Y-m-d H:i'],
            'reason' => ['required', 'string', 'max:500'],
        ])->validate();

        return DB::transaction(function () use ($actor, $data): CashCorrection {
            $settings = ShopSetting::query()->lockForUpdate()->findOrFail(ShopSetting::ID);
            $time = ShopPostingTime::fromLocal($data['local_time'], $settings);
            $utc = $time->utc()->format('Y-m-d H:i:s');
            $day = $time->toDateString();
            $reason = trim($data['reason']);
            if ($reason === '') {
                throw ValidationException::withMessages(['reason' => 'Explain why the correction is necessary.']);
            }
            $original = CashMovement::query()->lockForUpdate()->findOrFail($data['original_movement_id']);
            $amount = (int) $data['correct_amount_minor'];
            $hash = hash('sha256', json_encode([$actor->id, $original->id, $amount, $reason, $utc], JSON_THROW_ON_ERROR));
            $submission = strtolower($data['submission_id']);
            if ($old = CashCorrection::query()->where('submission_id', $submission)->first()) {
                if (hash_equals($old->request_hash, $hash)) {
                    return $old;
                }
                throw ValidationException::withMessages(['original_movement_id' => 'This submission already exists with different details.']);
            }

            ClosedBusinessDay::ensureOpen($day);
            if (!array_key_exists($original->kind, PostTillEntry::KINDS) || $original->occurred_at > $utc
                || CashCorrection::query()->where('original_movement_id', $original->id)->exists()) {
                throw ValidationException::withMessages(['original_movement_id' => 'Choose an earlier, uncorrected manual cash movement.']);
            }
            if ($original->currency !== \App\Enums\PostingCurrency::USD->value) {
                throw ValidationException::withMessages(['original_movement_id' => 'Corrections to ZiG till movements are not enabled yet.']);
            }
            $correct = $original->amount_delta_minor < 0 ? -$amount : $amount;
            $delta = $correct - $original->amount_delta_minor;
            if ($delta === 0) {
                throw ValidationException::withMessages(['correct_amount_minor' => 'Enter an amount that differs from the original.']);
            }
            $till = PostTillEntry::requireOpenTill($day, $utc);
            $common = ['actor_id' => $actor->id, 'amount_delta_minor' => $delta,
                'occurred_at' => $utc, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s')];
            $correction = CashCorrection::query()->create($common + ['till_day_id' => $till->id, 'business_date' => $day,
                'original_movement_id' => $original->id, 'submission_id' => $submission, 'request_hash' => $hash, 'reason' => $reason]);
            $till->movements()->create($common + ['kind' => 'cash_correction', 'source_type' => 'cash_correction', 'source_id' => $correction->id,
                'description' => 'Correction to movement #'.$original->id]);

            $this->audit->handle($actor, 'till.corrected', 'cash_correction', $correction->id, $time, $settings->timezone,
                before: ['original_amount_delta_minor' => $original->amount_delta_minor], after: ['correct_amount_delta_minor' => $correct,
                    'adjustment_delta_minor' => $delta, 'original_movement_id' => $original->id], reason: $reason);

            return $correction;
        }, 3);
    }
}
