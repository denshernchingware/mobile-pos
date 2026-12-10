<?php

namespace App\Actions;

use App\Enums\{PostingCurrency, ShopRole};
use App\Models\InventoryMovement;
use App\Models\OperatingExpense;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\TillClose;
use App\Models\User;
use App\Support\{ClosedBusinessDay, ExchangeRates, NativeTill, ShopPostingTime};
use Brick\Math\BigInteger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PostTillClose
{
    public function __construct(private RecordAuditEvent $audit, private ExchangeRates $rates) {}

    public function handle(User $actor, array $input): TillClose
    {
        if (!$actor->is_active || !in_array($actor->role, [ShopRole::Owner, ShopRole::Shopkeeper], true)) {
            throw new AuthorizationException;
        }

        $data = Validator::make($input, [
            'counted_amount_minor' => ['required', 'integer', 'min:0', 'max:999999999999999'],
            'counted_zwg_minor' => ['nullable', 'integer', 'min:0', 'max:999999999999999'],
            'local_time' => ['required', 'date_format:Y-m-d H:i'],
            'submission_id' => ['required', 'uuid'],
        ])->validate();

        return DB::transaction(function () use ($actor, $data): TillClose {
            $settings = ShopSetting::query()->lockForUpdate()->findOrFail(ShopSetting::ID);
            $occurred = ShopPostingTime::fromLocal($data['local_time'], $settings);
            $utc = $occurred->utc()->format('Y-m-d H:i:s');
            $day = $occurred->toDateString();
            $counted = (int) $data['counted_amount_minor'];
            $countedZwg = isset($data['counted_zwg_minor']) ? (int) $data['counted_zwg_minor'] : null;
            $submission = strtolower($data['submission_id']);

            if ($existing = TillClose::query()->where('submission_id', $submission)->first()) {
                if ($existing->actor_id === $actor->id && $existing->occurred_at === $utc && $existing->counted_amount_minor === $counted
                    && $existing->counted_zwg_minor === $countedZwg) {
                    return $existing;
                }
                throw ValidationException::withMessages(['counted_amount_minor' => 'This close submission has different details from the saved close.']);
            }

            if ($countedZwg !== null) {
                NativeTill::assertEnabled($settings, 'counted_zwg_minor');
            }
            ClosedBusinessDay::ensureOpen($day);
            $till = PostTillEntry::requireOpenTill($day, $utc);
            if ($countedZwg === null && $till->tracksZwg()) {
                $message = NativeTill::enabled($settings) ? 'Count the ZiG separately; enter zero if none was counted.'
                    : 'This till day tracks ZiG. Re-enable multicurrency to close it with both counts.';
                throw ValidationException::withMessages(['counted_zwg_minor' => $message]);
            }
            if ($till->movements()->where('occurred_at', '>', $utc)->exists()
                || Sale::query()->where('business_date', $day)->where('occurred_at', '>', $utc)->exists()
                || OperatingExpense::query()->where('business_date', $day)->where('occurred_at', '>', $utc)->exists()
                || \App\Models\StockCount::query()->where('business_date', $day)->where('occurred_at', '>', $utc)->exists()
                || InventoryMovement::query()->where('business_date', $day)->where('occurred_at', '>', $utc)->exists()) {
                throw ValidationException::withMessages(['local_time' => 'Closing time cannot precede transactions already posted for this day.']);
            }

            $expected = $till->expectedMinor();
            $variance = NativeTill::checkAmount(BigInteger::of($counted)->minus($expected), 'counted_amount_minor');
            $amounts = ['counted_amount_minor' => $counted, 'expected_amount_minor' => $expected, 'variance_minor' => $variance];
            if ($countedZwg !== null) {
                $expectedZwg = $till->expectedFor(PostingCurrency::ZWG);
                $varianceZwg = NativeTill::checkAmount(BigInteger::of($countedZwg)->minus($expectedZwg), 'counted_zwg_minor');
                $quote = $this->rates->quote(PostingCurrency::ZWG, $day);
                $combined = NativeTill::checkAmount(BigInteger::of($variance)->plus($quote->toBaseMinor($varianceZwg)), 'counted_zwg_minor');
                $amounts += ['counted_zwg_minor' => $countedZwg, 'expected_zwg_minor' => $expectedZwg, 'variance_zwg_minor' => $varianceZwg,
                    'combined_base_variance_minor' => $combined, 'exchange_rate_snapshot' => $quote->snapshot()];
            }
            $close = TillClose::query()->create([
                'till_day_id' => $till->id, 'actor_id' => $actor->id, 'submission_id' => $submission,
                'occurred_at' => $utc, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s'),
            ] + $amounts);

            $this->audit->handle($actor, 'till.closed', 'till_close', $close->id, $occurred, $settings->timezone,
                after: ['till_day_id' => $till->id] + $amounts);

            return $close;
        }, 3);
    }
}
