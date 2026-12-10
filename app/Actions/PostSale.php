<?php

namespace App\Actions;

use App\Enums\PaymentMethod;
use App\Enums\PostingCurrency;
use App\Enums\ShopRole;
use App\Models\InventoryMovement;
use App\Models\OpeningStockEntry;
use App\Models\Product;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\User;
use App\Support\{ExchangeRates, InventoryValuation, NativeTill};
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
    public function __construct(private RecordAuditEvent $audit, private ExchangeRates $rates) {}

    public function handle(User $actor, array $input): Sale
    {
        return $this->post($actor, $input);
    }

    public function replace(User $actor, array $input, Sale $original): Sale
    {
        if (!$actor->isOwner()) {
            throw new AuthorizationException;
        }
        return $this->post($actor, $input, $original);
    }

    public function previewZwg(User $actor, array $input): array
    {
        $this->authorize($actor);
        $data = $this->validateInput($input);
        $settings = ShopSetting::query()->findOrFail(ShopSetting::ID);
        NativeTill::assertEnabled($settings, 'tender_currency');
        if (($data['tender_currency'] ?? null) !== 'ZWG') {
            throw ValidationException::withMessages(['tender_currency' => 'Choose ZiG to quote the tender.']);
        }
        $occurred = \App\Support\ShopPostingTime::fromLocal($data['local_time'], $settings);
        $lines = $this->normalizeLines($data['lines']);
        $total = $this->sum(array_map(fn (array $line) => $line['quantity'] * $line['unit_price_minor'], $lines));
        return $this->buildZwgTender($actor, $data, $lines, $occurred->toDateString(), $total);
    }

    private function authorize(User $actor): void
    {
        if (!$actor->is_active || !in_array($actor->role, [ShopRole::Owner, ShopRole::Shopkeeper], true)) {
            throw new AuthorizationException;
        }
    }

    private function validateInput(array $input): array
    {
        return Validator::make($input, [
            'submission_id' => ['required', 'uuid'],
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'tender_currency' => ['nullable', 'in:USD,ZWG'],
            'tender_quote_token' => ['nullable', 'string', 'size:64'],
            'confirmed_tender_minor' => ['nullable', 'integer', 'min:0', 'max:'.PHP_INT_MAX],
            'local_time' => ['required', 'date_format:Y-m-d H:i'],
            'lines' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'lines.*' => ['required', 'array:product_id,quantity,unit_price_minor'],
            'lines.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'lines.*.unit_price_minor' => ['required', 'integer', 'min:0', 'max:999999999999'],
        ])->validate();
    }

    private function normalizeLines(array $lines): array
    {
        return collect($lines)->map(fn (array $line) => [
            'product_id' => (int) $line['product_id'], 'quantity' => (int) $line['quantity'],
            'unit_price_minor' => (int) $line['unit_price_minor'],
        ])->sortBy('product_id')->values()->all();

    }

    private function post(User $actor, array $input, ?Sale $original = null): Sale
    {
        $this->authorize($actor);
        $data = $this->validateInput($input);
        $lines = $this->normalizeLines($data['lines']);
        if (($data['tender_currency'] ?? null) !== 'ZWG' && (isset($data['tender_quote_token']) || isset($data['confirmed_tender_minor']))) {
            throw ValidationException::withMessages(['tender_currency' => 'ZiG confirmation does not apply to a USD sale.']);
        }

        return DB::transaction(function () use ($actor, $data, $lines, $original): Sale {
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
            $explicitCurrency = isset($data['tender_currency']) ? PostingCurrency::from($data['tender_currency']) : null;
            $currency = $explicitCurrency ?? PostingCurrency::USD;
            $quotedLines = $lines;
            $hash = hash('sha256', json_encode([$actor->id, $occurredAt, $payment->value, $lines,
                ...($explicitCurrency ? [$currency->value] : []),
                ...($currency === PostingCurrency::ZWG ? [$data['tender_quote_token'] ?? null, isset($data['confirmed_tender_minor']) ? (int) $data['confirmed_tender_minor'] : null, $original?->id] : [])], JSON_THROW_ON_ERROR));
            $submission = strtolower($data['submission_id']);
            if ($existing = Sale::query()->where('submission_id', $submission)->first()) {
                if (hash_equals($existing->request_hash, $hash)) {
                    return $existing;
                }
                throw ValidationException::withMessages(['lines' => 'This submission was already used with different sale details.']);
            }

            if ($original?->tender_currency === 'ZWG' && $currency !== PostingCurrency::ZWG) {
                throw ValidationException::withMessages(['tender_currency' => 'A ZiG replacement must keep its original currency. Reverse first and record a new confirmed sale to change the tender currency.']);
            }
            if ($explicitCurrency || $payment->requiresMulticurrency()) {
                NativeTill::assertEnabled($settings, $explicitCurrency ? 'tender_currency' : 'payment_method');
            }
            if ($payment->requiresMulticurrency() && !$explicitCurrency) {
                throw ValidationException::withMessages(['tender_currency' => 'Choose the actual currency paid.']);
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
            $tender = [];
            if ($explicitCurrency) {
                if ($currency === PostingCurrency::ZWG && $original) {
                    if ($original->tender_currency !== 'ZWG' || $total !== $original->total_minor) {
                        throw ValidationException::withMessages(['tender_currency' => 'A ZiG replacement must keep the original USD subtotal. To reprice it, reverse it without a replacement and record a new sale with confirmed tender.']);
                    }
                    $tender = ['tender_currency'=>'ZWG', 'native_tender_minor'=>$original->native_tender_minor,
                        'exchange_rate_snapshot'=>$original->exchange_rate_snapshot];
                } elseif ($currency === PostingCurrency::ZWG) {
                    $current = $this->buildZwgTender($actor, $data, $quotedLines, $common['business_date'], $total);
                    if (!isset($data['tender_quote_token']) || !hash_equals($current['token'], $data['tender_quote_token'])) {
                        throw ValidationException::withMessages(['tender_currency' => 'Refresh the ZiG quote; the rate or sale details may have changed.']);
                    }
                    if (!isset($data['confirmed_tender_minor']) || (int) $data['confirmed_tender_minor'] !== $current['native_tender_minor']) {
                        throw ValidationException::withMessages(['confirmed_tender_minor' => 'Confirm the exact ZiG amount shown. Partial or different amounts cannot be posted here.']);
                    }
                    $tender = array_intersect_key($current, array_flip(['tender_currency','native_tender_minor','exchange_rate_snapshot']));
                } else {
                    $tender = ['tender_currency'=>'USD','native_tender_minor'=>$total,'exchange_rate_snapshot'=>$this->rates->quote($currency, $common['business_date'])->snapshot()];
                }
                if ($till && $currency === PostingCurrency::ZWG && $till->opening_zwg_minor === null) {
                    throw ValidationException::withMessages(['tender_currency' => 'Record a ZiG opening count before accepting physical ZiG cash.']);
                }
            }
            $sale = Sale::query()->create($common + ['submission_id' => $submission, 'request_hash' => $hash,
                'payment_method' => $payment, 'total_minor' => $total, 'cost_minor' => $cost, 'receipt_label' => $settings->till_label] + $tender);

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
                ] + ($currency === PostingCurrency::ZWG ? ['currency'=>$currency->value, 'native_amount_delta_minor'=>$sale->native_tender_minor,
                    'exchange_rate_snapshot'=>$sale->exchange_rate_snapshot] : []));
            }

            $this->audit->handle($actor, 'sales.posted', 'sale', $sale->id, $occurred, $settings->timezone,
                after: ['reference' => $sale->reference, 'payment_method' => $payment->value, 'total_minor' => $total,
                    'cost_minor' => $cost, 'lines' => $lines] + $tender);

            return $sale;
        }, 3);
    }

    private function buildZwgTender(User $actor, array $data, array $lines, string $businessDate, int $total): array
    {
        try {
            $quote = $this->rates->quote(PostingCurrency::ZWG, $businessDate);
            $native = $quote->fromBaseMinor($total);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['tender_currency' => [$exception->getMessage()]]);
        }
        if ($total > 0 && $native === 0) {
            throw ValidationException::withMessages(['tender_currency' => 'Converted tender rounds to zero. Review the rate or currency.']);
        }
        $token = hash_hmac('sha256', json_encode([$actor->id, strtolower($data['submission_id']), $data['local_time'],
            $data['payment_method'], $lines, $quote->exchangeRateId, $quote->quotePerBase, $native], JSON_THROW_ON_ERROR), (string) config('app.key'));

        return ['tender_currency'=>'ZWG', 'native_tender_minor'=>$native, 'exchange_rate_snapshot'=>$quote->snapshot(),
            'base_total_minor'=>$total, 'business_date'=>$businessDate, 'token'=>$token];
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
