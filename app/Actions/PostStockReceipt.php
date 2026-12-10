<?php

namespace App\Actions;

use App\Enums\{PostingCurrency, ShopRole};
use App\Models\InventoryMovement;
use App\Models\OpeningStockEntry;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\ShopSetting;
use App\Models\StockReceipt;
use App\Models\User;
use App\Support\{ExchangeRates, NativeTill};
use Brick\Math\{BigInteger, RoundingMode};
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PostStockReceipt
{
    public function __construct(private RecordAuditEvent $audit, private ExchangeRates $rates) {}

    public function handle(User $actor, array $input): StockReceipt
    {
        if (!$actor->is_active || !in_array($actor->role, [ShopRole::Owner, ShopRole::Shopkeeper], true)) {
            throw new AuthorizationException;
        }

        $data = Validator::make($input, [
            'submission_id' => ['required', 'uuid'],
            'reference' => ['required', 'string', 'max:100'],
            'purchase_id' => ['nullable', 'integer', 'exists:purchases,id'],
            'supplier_reference' => ['nullable', 'string', 'max:100'],
            'cost_currency' => ['nullable', 'in:USD,ZWG'],
            'local_time' => ['required', 'date_format:Y-m-d H:i'],
            'lines' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'lines.*' => ['required', 'array:product_id,quantity,unit_cost_minor'],
            'lines.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'lines.*.unit_cost_minor' => ['required', 'integer', 'min:0', 'max:1000000000'],
        ])->validate();
        $lines = collect($data['lines'])->map(fn (array $line) => [
            'product_id' => (int) $line['product_id'], 'quantity' => (int) $line['quantity'],
            'unit_cost_minor' => (int) $line['unit_cost_minor'],
        ])->sortBy('product_id')->values()->all();

        return DB::transaction(function () use ($actor, $data, $lines): StockReceipt {
            $settings = ShopSetting::query()->lockForUpdate()->findOrFail(ShopSetting::ID);
            if (!$settings->timezone || !$settings->currency) {
                throw ValidationException::withMessages(['local_time' => 'Configure Shop Settings before receiving stock.']);
            }

            $occurred = CarbonImmutable::createFromFormat('!Y-m-d H:i', $data['local_time'], $settings->timezone);
            if ($occurred->format('Y-m-d H:i') !== $data['local_time'] || $occurred->isFuture()) {
                throw ValidationException::withMessages(['local_time' => 'Enter a valid shop-local time that is not in the future.']);
            }

            $occurredAt = $occurred->utc()->format('Y-m-d H:i:s');
            $common = ['actor_id' => $actor->id, 'occurred_at' => $occurredAt,
                'business_date' => $occurred->toDateString(), 'recorded_at' => now('UTC')->format('Y-m-d H:i:s')];
            $payload = ['reference' => trim($data['reference']), 'supplier_reference' => $data['supplier_reference'] ?? null];
            if (!empty($data['purchase_id'])) {
                $payload['purchase_id'] = (int) $data['purchase_id'];
            }
            $explicitCurrency = isset($data['cost_currency']) ? PostingCurrency::from($data['cost_currency']) : null;
            $hash = hash('sha256', json_encode([$actor->id, $occurredAt, $payload, $lines, ...($explicitCurrency ? [$explicitCurrency->value] : [])], JSON_THROW_ON_ERROR));
            $submission = strtolower($data['submission_id']);
            if ($existing = StockReceipt::query()->where('submission_id', $submission)->first()) {
                if (hash_equals($existing->request_hash, $hash)) {
                    return $existing;
                }
                throw ValidationException::withMessages(['reference' => 'This submission was already used with different details.']);
            }

            \App\Support\ClosedBusinessDay::ensureOpen($common['business_date']);
            $purchase = null;
            $ordered = collect();
            if (isset($payload['purchase_id'])) {
                $purchase = Purchase::query()->lockForUpdate()->findOrFail($payload['purchase_id']);
                if ($purchase->voidRecord()->exists()) {
                    throw ValidationException::withMessages(['purchase_id' => 'Cannot receive against a voided purchase.']);
                }
                if ($purchase->occurred_at > $occurredAt) {
                    throw ValidationException::withMessages(['purchase_id' => 'Receipt cannot predate the purchase.']);
                }
                $ordered = $purchase->lines()->get()->keyBy('product_id');
                foreach ($lines as $line) {
                    $item = $ordered->get($line['product_id']);
                    if (!$item || $item->quantity - $purchase->receivedQuantity($line['product_id']) < $line['quantity']) {
                        throw ValidationException::withMessages(['lines' => 'Receipt products and quantities must fit the remaining purchase.']);
                    }
                }
            }
            $products = Product::query()->whereIn('id', array_column($lines, 'product_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($lines as $line) {
                $product = $products->get($line['product_id']);
                $opened = OpeningStockEntry::query()->where('product_id', $line['product_id'])->first();
                if (InventoryMovement::query()->where('product_id', $line['product_id'])->where('occurred_at', '>', $occurredAt)->exists()) {
                    throw ValidationException::withMessages(['local_time' => 'Receipt time cannot precede later stock movements for an item.']);
                }
                if (!$product?->is_active || !$opened || $opened->occurred_at > $occurredAt) {
                    throw ValidationException::withMessages(['lines' => 'Receive only active products with opening stock posted no later than the receipt.']);
                }
            }

            $snapshot = [];
            $invoiceCurrency = $purchase?->invoice_currency ? PostingCurrency::from($purchase->invoice_currency) : null;
            if ($explicitCurrency && $purchase && $explicitCurrency !== ($invoiceCurrency ?? PostingCurrency::USD)) {
                throw ValidationException::withMessages(['cost_currency' => 'Use the linked invoice currency, or leave this field blank.']);
            }
            if ($explicitCurrency || $invoiceCurrency) {
                NativeTill::assertEnabled($settings, 'cost_currency');
                $currency = $invoiceCurrency ?? $explicitCurrency;
                $quote = $invoiceCurrency ? null : $this->rates->quote($currency, $common['business_date']);
                $snapshot = ['cost_currency' => $currency->value, 'exchange_rate_snapshot' => $invoiceCurrency ? $purchase->exchange_rate_snapshot : $quote->snapshot()];
                foreach ($lines as &$line) {
                    $quantity = $line['quantity'];
                    $cost = $line['unit_cost_minor'];
                    if ($invoiceCurrency) {
                        $item = $ordered->get($line['product_id']);
                        if ($cost !== (int) $item->native_unit_cost_minor) {
                            throw ValidationException::withMessages(['lines' => 'Linked receipt cost must match the frozen invoice unit cost.']);
                        }
                        $baseLeft = BigInteger::of($item->base_total_minor)->minus($purchase->receivedBaseMinor($line['product_id']));
                        $quantityLeft = $item->quantity - $purchase->receivedQuantity($line['product_id']);
                        $base = NativeTill::checkAmount($baseLeft->multipliedBy($quantity)->dividedBy($quantityLeft, RoundingMode::HalfUp), 'lines');
                    } else {
                        $base = $quote->toBaseMinor($quantity * $cost);
                    }
                    $line += ['native_unit_cost_minor' => $cost, 'native_total_minor' => $quantity * $cost, 'base_total_minor' => $base];
                    $line['unit_cost_minor'] = BigInteger::of($base)->dividedBy($quantity, RoundingMode::HalfUp)->toInt();
                }
                unset($line);
            }
            $receipt = StockReceipt::query()->create($common + $payload + ['submission_id' => $submission, 'request_hash' => $hash] + $snapshot);
            foreach ($lines as $line) {
                $receipt->lines()->create($line);
                InventoryMovement::query()->create($common + [
                    'product_id' => $line['product_id'], 'source_type' => 'stock_receipt', 'source_id' => $receipt->id,
                    'quantity_delta' => $line['quantity'], 'value_delta_minor' => $line['base_total_minor'] ?? $line['quantity'] * $line['unit_cost_minor'],
                ]);
            }
            $this->audit->handle($actor, 'inventory.received', 'stock_receipt', $receipt->id, $occurred, $settings->timezone,
                after: $payload + ['lines' => $lines] + $snapshot);

            return $receipt;
        }, 3);
    }
}
