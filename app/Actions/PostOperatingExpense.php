<?php

namespace App\Actions;

use App\Enums\ShopRole;
use App\Models\OperatingExpense;
use App\Models\ShopSetting;
use App\Models\User;
use App\Support\ShopPostingTime;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PostOperatingExpense
{
    public const CATEGORIES = [
        'rent' => 'Rent', 'electricity' => 'Electricity', 'transport' => 'Transport',
        'food' => 'Food', 'wages' => 'Wages', 'other' => 'Other',
    ];
    public const SOURCES = ['till' => 'Paid from the till', 'external' => 'Paid outside the till'];

    public function __construct(private RecordAuditEvent $audit) {}

    public function handle(User $actor, array $input): OperatingExpense
    {
        if (!$actor->is_active || !in_array($actor->role, [ShopRole::Owner, ShopRole::Shopkeeper], true)) {
            throw new AuthorizationException;
        }
        $data = Validator::make($input, [
            'submission_id' => ['required', 'uuid'],
            'local_time' => ['required', 'date_format:Y-m-d H:i'],
            'category' => ['required', Rule::in(array_keys(self::CATEGORIES))],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:999999999999999'],
            'description' => ['required', 'string', 'max:250'],
            'payment_source' => ['required', Rule::in(array_keys(self::SOURCES))],
        ])->validate();

        return DB::transaction(function () use ($actor, $data): OperatingExpense {
            $settings = ShopSetting::query()->lockForUpdate()->findOrFail(ShopSetting::ID);
            $occurred = ShopPostingTime::fromLocal($data['local_time'], $settings);
            $common = ['actor_id' => $actor->id, 'occurred_at' => $occurred->utc()->format('Y-m-d H:i:s'),
                'recorded_at' => now('UTC')->format('Y-m-d H:i:s')];
            $day = $occurred->toDateString();
            $payload = ['category' => $data['category'], 'amount_minor' => (int) $data['amount_minor'],
                'description' => trim($data['description']), 'payment_source' => $data['payment_source']];
            $hash = hash('sha256', json_encode([$actor->id, $common['occurred_at'], $payload], JSON_THROW_ON_ERROR));
            $submission = strtolower($data['submission_id']);
            if ($existing = OperatingExpense::query()->where('submission_id', $submission)->first()) {
                if (hash_equals($existing->request_hash, $hash)) {
                    return $existing;
                }
                throw ValidationException::withMessages(['amount_minor' => 'This submission already exists with different details.']);
            }

            \App\Support\ClosedBusinessDay::ensureOpen($day);
            $till = $payload['payment_source'] === 'till' ? PostTillEntry::requireOpenTill($day, $common['occurred_at']) : null;
            $expense = OperatingExpense::query()->create($common + $payload + ['business_date' => $day,
                'submission_id' => $submission, 'request_hash' => $hash]);

            if ($till) {
                $till->movements()->create($common + ['kind' => 'operating_expense', 'amount_delta_minor' => -$expense->amount_minor,
                    'description' => $expense->description, 'source_type' => 'operating_expense', 'source_id' => $expense->id]);
            }
            $this->audit->handle($actor, 'expenses.posted', 'operating_expense', $expense->id, $occurred, $settings->timezone,
                after: $payload + ['till_day_id' => $till?->id]);

            return $expense;
        }, 3);
    }
}
