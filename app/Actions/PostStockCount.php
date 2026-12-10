<?php

namespace App\Actions;

use App\Enums\ShopRole;
use App\Models\InventoryMovement;
use App\Models\OpeningStockEntry;
use App\Models\Product;
use App\Models\ShopSetting;
use App\Models\StockCount;
use App\Models\User;
use App\Support\ClosedBusinessDay;
use App\Support\ShopPostingTime;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PostStockCount
{
    public function __construct(private RecordAuditEvent $audit) {}

    public function handle(User $actor, array $input): StockCount
    {
        if (!$actor->is_active || !in_array($actor->role, [ShopRole::Owner, ShopRole::Shopkeeper], true)) {
            throw new AuthorizationException;
        }
        $data = Validator::make($input, [
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'counted_quantity' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'local_time' => ['required', 'date_format:Y-m-d H:i'],
            'submission_id' => ['required', 'uuid'],
        ])->validate();

        return DB::transaction(function () use ($actor, $data): StockCount {
            $settings = ShopSetting::query()->lockForUpdate()->findOrFail(ShopSetting::ID);
            $occurred = ShopPostingTime::fromLocal($data['local_time'], $settings);
            $utc = $occurred->utc()->format('Y-m-d H:i:s');
            $day = $occurred->toDateString();
            $productId = (int) $data['product_id'];
            $counted = (int) $data['counted_quantity'];
            $submission = strtolower($data['submission_id']);
            if ($existing = StockCount::query()->where('submission_id', $submission)->first()) {
                if ($existing->actor_id === $actor->id && $existing->product_id === $productId
                    && $existing->occurred_at === $utc && $existing->counted_quantity === $counted) {
                    return $existing;
                }
                throw ValidationException::withMessages(['counted_quantity' => 'This submission already exists with different count details.']);
            }

            ClosedBusinessDay::ensureOpen($day);
            $product = Product::query()->lockForUpdate()->findOrFail($productId);
            if (!$product->is_active || !OpeningStockEntry::query()->where('product_id', $productId)->where('occurred_at', '<=', $utc)->exists()) {
                throw ValidationException::withMessages(['product_id' => 'Choose an active product opened by the count time.']);
            }

            $snapshot = InventoryMovement::query()->where('product_id', $productId)->where('occurred_at', '<=', $utc)
                ->selectRaw('SUM(quantity_delta) AS expected, MAX(id) AS latest_id')->firstOrFail();
            $expected = (int) $snapshot->expected;
            $count = StockCount::query()->create([
                'product_id' => $productId, 'actor_id' => $actor->id, 'submission_id' => $submission,
                'occurred_at' => $utc, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s'),
                'business_date' => $day, 'counted_quantity' => $counted, 'expected_quantity' => $expected,
                'variance_quantity' => $counted - $expected, 'as_of_movement_id' => $snapshot->latest_id,
            ]);
            $this->audit->handle($actor, 'inventory.counted', 'stock_count', $count->id, $occurred, $settings->timezone,
                after: $count->only(['product_id', 'counted_quantity', 'expected_quantity', 'variance_quantity', 'as_of_movement_id']));

            return $count;
        }, 3);
    }
}
