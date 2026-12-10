<?php

namespace App\Actions;

use App\Models\InventoryMovement;
use App\Models\OpeningStockEntry;
use App\Models\Product;
use App\Models\ShopSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PostOpeningStock
{
    public function __construct(private RecordAuditEvent $audit) {}

    public function handle(User $actor, array $input): OpeningStockEntry
    {
        if (!$actor->isOwner()) {
            throw new AuthorizationException;
        }

        $data = Validator::make($input, [
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'submission_id' => ['required', 'uuid'],
            'quantity' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'unit_cost_minor' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'local_time' => ['required', 'date_format:Y-m-d H:i'],
        ])->validate();

        return DB::transaction(function () use ($actor, $data): OpeningStockEntry {
            // Shared settings lock serializes initial postings with currency/timezone changes.
            $settings = ShopSetting::query()->lockForUpdate()->findOrFail(ShopSetting::ID);
            if (!$settings->timezone || !$settings->currency) {
                throw ValidationException::withMessages(['product_id' => 'Configure currency and timezone in Shop Settings first.']);
            }

            $product = Product::query()->lockForUpdate()->findOrFail($data['product_id']);
            $occurred = CarbonImmutable::createFromFormat('!Y-m-d H:i', $data['local_time'], $settings->timezone);
            if ($occurred->format('Y-m-d H:i') !== $data['local_time'] || $occurred->isFuture()) {
                throw ValidationException::withMessages(['local_time' => 'Enter a valid shop-local time that is not in the future.']);
            }

            $quantity = (int) $data['quantity'];
            $cost = isset($data['unit_cost_minor']) ? (int) $data['unit_cost_minor'] : null;
            $utc = $occurred->utc()->format('Y-m-d H:i:s');
            $submission = strtolower($data['submission_id']);

            if ($existing = OpeningStockEntry::query()->where('submission_id', $submission)->first()) {
                if ($existing->product_id === $product->id && $existing->actor_id === $actor->id
                    && $existing->quantity === $quantity && $existing->unit_cost_minor === $cost
                    && $existing->occurred_at === $utc) {
                    return $existing;
                }
                throw ValidationException::withMessages(['product_id' => 'This submission was already used with different data.']);
            }

            \App\Support\ClosedBusinessDay::ensureOpen($occurred->toDateString());
            if (!$product->is_active || OpeningStockEntry::query()->where('product_id', $product->id)->exists()) {
                throw ValidationException::withMessages(['product_id' => 'Choose an active product without posted opening stock.']);
            }

            $shared = [
                'product_id' => $product->id, 'actor_id' => $actor->id, 'occurred_at' => $utc,
                'business_date' => $occurred->toDateString(), 'recorded_at' => now('UTC')->format('Y-m-d H:i:s'),
            ];
            $entry = OpeningStockEntry::query()->create($shared + [
                'submission_id' => $submission, 'quantity' => $quantity, 'unit_cost_minor' => $cost,
            ]);
            $movement = InventoryMovement::query()->create($shared + [
                'source_type' => 'opening_stock', 'source_id' => $entry->id,
                'quantity_delta' => $quantity, 'value_delta_minor' => $quantity === 0 ? 0 : ($cost === null ? null : $quantity * $cost),
            ]);
            $this->audit->handle($actor, 'inventory.opened', 'opening_stock', $entry->id, $occurred, $settings->timezone,
                after: ['product_id' => $product->id, 'quantity' => $quantity, 'unit_cost_minor' => $cost, 'movement_id' => $movement->id]);

            return $entry;
        }, 3);
    }
}
