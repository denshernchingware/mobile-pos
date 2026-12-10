<?php

namespace App\Actions;

use App\Enums\PaymentMethod;
use App\Enums\ShopRole;
use App\Models\InventoryMovement;
use App\Models\OpeningStockEntry;
use App\Models\Product;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\User;
use App\Support\InventoryValuation;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PostSale
{
    public function __construct(private RecordAuditEvent $audit) {}

    public function handle(User $actor, array $input): Sale
    {
        if (!$actor->is_active || !in_array($actor->role, [ShopRole::Owner, ShopRole::Shopkeeper], true)) {
            throw new AuthorizationException;
        }

        $data = Validator::make($input, [
            'submission_id' => ['required', 'uuid'],
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'local_time' => ['required', 'date_format:Y-m-d H:i'],
            'lines' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'lines.*' => ['required', 'array:product_id,quantity,unit_price_minor'],
            'lines.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'lines.*.unit_price_minor' => ['required', 'integer', 'min:0', 'max:999999999999'],
        ])->validate();
        $lines = collect($data['lines'])->map(fn (array $line) => [
            'product_id' => (int) $line['product_id'], 'quantity' => (int) $line['quantity'],
            'unit_price_minor' => (int) $line['unit_price_minor'],
        ])->sortBy('product_id')->values()->all();

        return DB::transaction(function () use ($actor, $data, $lines): Sale {
            $settings = ShopSetting::query()->lockForUpdate()->findOrFail(ShopSetting::ID);
            if (!$settings->currency || !$settings->timezone) {
                throw ValidationException::withMessages(['local_time' => 'Configure Shop Settings before recording sales.']);
            }

            $occurred = CarbonImmutable::createFromFormat('!Y-m-d H:i', $data['local_time'], $settings->timezone);
            if ($occurred->format('Y-m-d H:i') !== $data['local_time'] || $occurred->isFuture()) {
                throw ValidationException::withMessages(['local_time' => 'Enter a valid shop-local time that is not in the future.']);
            }

            $occurredAt = $occurred->utc()->format('Y-m-d H:i:s');
            $common = ['actor_id' => $actor->id, 'occurred_at' => $occurredAt,
                'business_date' => $occurred->toDateString(), 'recorded_at' => now('UTC')->format('Y-m-d H:i:s')];
            $payment = PaymentMethod::from($data['payment_method']);
            $hash = hash('sha256', json_encode([$actor->id, $occurredAt, $payment->value, $lines], JSON_THROW_ON_ERROR));
            $submission = strtolower($data['submission_id']);
            if ($existing = Sale::query()->where('submission_id', $submission)->first()) {
                if (hash_equals($existing->request_hash, $hash)) {
                    return $existing;
                }
                throw ValidationException::withMessages(['lines' => 'This submission was already used with different sale details.']);
            }

            \App\Support\ClosedBusinessDay::ensureOpen($common['business_date']);
            $till = $payment === PaymentMethod::Cash ? PostTillEntry::requireOpenTill($common['business_date'], $occurredAt) : null;
            $products = Product::query()->whereIn('id', array_column($lines, 'product_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($lines as &$line) {
                $product = $products->get($line['product_id']);
                if (!$product?->is_active || !OpeningStockEntry::query()->where('product_id', $line['product_id'])->exists()) {
                    throw ValidationException::withMessages(['lines' => 'Sell only active products with opening stock posted.']);
                }
                if (InventoryMovement::query()->where('product_id', $product->id)->where('occurred_at', '>', $occurredAt)->exists()) {
                    throw ValidationException::withMessages(['local_time' => 'Sale time cannot precede later stock movements for an item.']);
                }

                $stock = InventoryValuation::forProduct($product->id);
                if ($stock['quantity'] < $line['quantity']) {
                    throw ValidationException::withMessages(['lines' => "Not enough recorded stock for {$product->name}."]);
                }

                $line['total_minor'] = $line['quantity'] * $line['unit_price_minor'];
                $line['cost_minor'] = $stock['value_minor'] === null ? null : BigInteger::of($stock['value_minor'])
                    ->multipliedBy($line['quantity'])->dividedBy($stock['quantity'], RoundingMode::HalfUp)->toInt();
            }
            unset($line);
            $total = $this->sum(array_column($lines, 'total_minor'));
            $costs = array_column($lines, 'cost_minor');
            $cost = in_array(null, $costs, true) ? null : $this->sum($costs);
            $sale = Sale::query()->create($common + ['submission_id' => $submission, 'request_hash' => $hash,
                'payment_method' => $payment, 'total_minor' => $total, 'cost_minor' => $cost, 'receipt_label' => $settings->till_label]);

            foreach ($lines as $line) {
                $sale->lines()->create($line + ['product_label' => $products->get($line['product_id'])->name]);
                InventoryMovement::query()->create($common + [
                    'product_id' => $line['product_id'], 'source_type' => 'sale', 'source_id' => $sale->id,
                    'quantity_delta' => -$line['quantity'], 'value_delta_minor' => $line['cost_minor'] === null ? null : -$line['cost_minor'],
                ]);
            }

            if ($till) {
                $till->movements()->create([
                    'actor_id' => $actor->id, 'occurred_at' => $occurredAt, 'recorded_at' => $common['recorded_at'],
                    'kind' => 'cash_sale', 'amount_delta_minor' => $total, 'source_type' => 'sale', 'source_id' => $sale->id,
                ]);
            }

            $this->audit->handle($actor, 'sales.posted', 'sale', $sale->id, $occurred, $settings->timezone,
                after: ['reference' => $sale->reference, 'payment_method' => $payment->value, 'total_minor' => $total,
                    'cost_minor' => $cost, 'lines' => $lines]);

            return $sale;
        }, 3);
    }

    private function sum(array $values): int
    {
        $total = array_reduce($values, fn (BigInteger $sum, int $amount) => $sum->plus($amount), BigInteger::zero());
        if ($total->isGreaterThan(PHP_INT_MAX)) {
            throw ValidationException::withMessages(['lines' => 'Sale amount exceeds the supported range.']);
        }

        return $total->toInt();
    }
}
