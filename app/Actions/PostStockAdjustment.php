<?php

namespace App\Actions;

use App\Models\InventoryMovement;
use App\Models\OpeningStockEntry;
use App\Models\Product;
use App\Models\ShopSetting;
use App\Models\StockAdjustment;
use App\Models\StockCount;
use App\Models\User;
use App\Support\ClosedBusinessDay;
use App\Support\InventoryValuation;
use App\Support\ShopPostingTime;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PostStockAdjustment
{
    public function __construct(private RecordAuditEvent $audit) {}

    public function handle(User $actor, array $input): StockAdjustment
    {
        if (!$actor->isOwner()) {
            throw new AuthorizationException;
        }
        $data = Validator::make($input, [
            'submission_id' => ['required', 'uuid'],
            'kind' => ['required', 'in:damaged,missing,count_discrepancy'],
            'stock_count_id' => ['required_if:kind,count_discrepancy', 'nullable', 'integer', 'exists:stock_counts,id'],
            'product_id' => ['required_unless:kind,count_discrepancy', 'nullable', 'integer', 'exists:products,id'],
            'quantity' => ['required_unless:kind,count_discrepancy', 'nullable', 'integer', 'min:1', 'max:1000000000'],
            'local_time' => ['required', 'date_format:Y-m-d H:i'],
            'reason' => ['required', 'string', 'max:500'],
        ])->validate();

        return DB::transaction(function () use ($actor, $data): StockAdjustment {
            $settings = ShopSetting::query()->lockForUpdate()->findOrFail(ShopSetting::ID);
            $time = ShopPostingTime::fromLocal($data['local_time'], $settings);
            $utc = $time->utc()->format('Y-m-d H:i:s');
            $day = $time->toDateString();
            $kind = $data['kind'];
            $reason = trim($data['reason']);
            if ($reason === '') {
                throw ValidationException::withMessages(['reason' => 'Explain why the adjustment is necessary.']);
            }

            $count = $kind === 'count_discrepancy' ? StockCount::query()->findOrFail($data['stock_count_id']) : null;
            $productId = $count?->product_id ?? (int) $data['product_id'];
            $delta = $count?->variance_quantity ?? -(int) $data['quantity'];
            $hash = hash('sha256', json_encode([$actor->id, $kind, $count?->id, $productId, $delta, $reason, $utc], JSON_THROW_ON_ERROR));
            $submission = strtolower($data['submission_id']);
            if ($old = StockAdjustment::query()->where('submission_id', $submission)->first()) {
                if (hash_equals($old->request_hash, $hash)) {
                    return $old;
                }
                throw ValidationException::withMessages(['kind' => 'This submission already exists with different details.']);
            }

            ClosedBusinessDay::ensureOpen($day);
            $product = Product::query()->lockForUpdate()->findOrFail($productId);
            if (!OpeningStockEntry::query()->where('product_id', $product->id)->exists()
                || InventoryMovement::query()->where('product_id', $product->id)->where('occurred_at', '>', $utc)->exists()) {
                throw ValidationException::withMessages(['local_time' => 'Choose an opened product and a time at or after its latest stock movement.']);
            }

            if ($count && ($delta === 0 || $count->occurred_at > $utc
                || StockCount::query()->where('product_id', $productId)->where(fn ($q) => $q->where('occurred_at', '>', $count->occurred_at)
                    ->orWhere(fn ($q) => $q->where('occurred_at', $count->occurred_at)->where('id', '>', $count->id)))->exists()
                || StockAdjustment::query()->where('stock_count_id', $count->id)->exists()
                || InventoryMovement::query()->where('product_id', $productId)->where('id', '>', $count->as_of_movement_id)
                    ->where(fn ($q) => $q->whereIn('source_type', ['stock_adjustment', 'sale_reversal', 'stock_receipt_reversal'])
                        ->orWhere('occurred_at', '<=', $count->occurred_at))->exists())) {
                throw ValidationException::withMessages(['stock_count_id' => 'This discrepancy is already settled, has no difference, or may be stale. Record a fresh count before adjusting.']);
            }

            $valuation = InventoryValuation::forProduct($productId);
            if ($valuation['quantity'] + $delta < 0) {
                throw ValidationException::withMessages(['quantity' => 'The adjustment would reduce recorded stock below zero.']);
            }

            $valueDelta = $valuation['quantity'] && $valuation['value_minor'] !== null
                ? BigInteger::of($valuation['value_minor'])->multipliedBy($delta)->dividedBy($valuation['quantity'], RoundingMode::HalfUp)->toInt()
                : null;
            $common = ['product_id' => $productId, 'actor_id' => $actor->id, 'quantity_delta' => $delta,
                'value_delta_minor' => $valueDelta, 'business_date' => $day, 'occurred_at' => $utc, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s')];
            $adjustment = StockAdjustment::query()->create($common + ['submission_id' => $submission, 'request_hash' => $hash,
                'stock_count_id' => $count?->id, 'kind' => $kind, 'reason' => $reason]);
            InventoryMovement::query()->create($common + ['source_type' => 'stock_adjustment', 'source_id' => $adjustment->id]);
            $this->audit->handle($actor, 'inventory.adjusted', 'stock_adjustment', $adjustment->id, $time, $settings->timezone,
                before: ['quantity' => $valuation['quantity']], after: ['quantity' => $valuation['quantity'] + $delta,
                    'quantity_delta' => $delta, 'stock_count_id' => $count?->id, 'kind' => $kind], reason: $reason);

            return $adjustment;
        }, 3);
    }
}
