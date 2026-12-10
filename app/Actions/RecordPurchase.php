<?php
namespace App\Actions;

use App\Enums\PostingCurrency;
use App\Models\{Product, Purchase, ShopSetting, Supplier, User};
use App\Support\{ClosedBusinessDay, ExchangeRates, NativeTill, ShopPostingTime};
use Brick\Math\BigInteger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Validation\ValidationException;

final class RecordPurchase
{
    public function __construct(private RecordAuditEvent $audit, private ExchangeRates $rates) {}

    public function addSupplier(User $actor, string $name): Supplier
    {
        $this->authorize($actor);
        $name = trim($name);
        Validator::make(['name' => $name], ['name' => ['required', 'string', 'max:120']])->validate();
        return DB::transaction(function () use ($actor, $name) {
            $settings = ShopSetting::query()->lockForUpdate()->findOrFail(ShopSetting::ID);
            if (!$settings->timezone || !$settings->currency) {
                throw ValidationException::withMessages(['name' => 'Configure shop settings first.']);
            }
            $supplier = Supplier::query()->firstOrCreate(['name' => $name], ['actor_id' => $actor->id]);
            if ($supplier->wasRecentlyCreated) {
                $this->audit->handle($actor, 'supplier.created', 'supplier', $supplier->id, now($settings->timezone)->toImmutable(), $settings->timezone, after: ['name' => $name]);
            }
            return $supplier;
        }, 3);
    }

    public static function referenceForSubmission(string $submissionId): string
    {
        return 'PUR-'.strtoupper($submissionId);
    }

    public function handle(User $actor, array $input): Purchase
    {
        $this->authorize($actor);
        $data = Validator::make($input, [
            'replaces_purchase_id' => ['nullable', 'integer', 'exists:purchases,id'],
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'reference' => ['nullable', 'string', 'max:100'],
            'invoice_currency' => ['nullable', 'in:USD,ZWG'],
            'local_time' => ['required', 'date_format:Y-m-d H:i'],
            'submission_id' => ['required', 'uuid'],
            'lines' => ['required', 'list', 'min:1', 'max:50'],
            'lines.*' => ['required', 'array:product_id,quantity,unit_cost_minor'],
            'lines.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:100000000'],
            'lines.*.unit_cost_minor' => ['required', 'integer', 'min:0', 'max:100000000'],
        ])->validate();
        $lines = collect($data['lines'])->map(fn (array $line) => [
            'product_id' => (int) $line['product_id'], 'quantity' => (int) $line['quantity'], 'unit_cost_minor' => (int) $line['unit_cost_minor'],
        ])->sortBy('product_id')->values()->all();

        return DB::transaction(function () use ($actor, $data, $lines) {
            $settings = ShopSetting::query()->lockForUpdate()->findOrFail(ShopSetting::ID);
            $time = ShopPostingTime::fromLocal($data['local_time'], $settings);
            $submission = strtolower($data['submission_id']);
            $providedReference = trim($data['reference'] ?? '');
            $automatic = $providedReference === '';
            $reference = $automatic ? self::referenceForSubmission($submission) : $providedReference;
            $supplier = (int) $data['supplier_id'];
            $native = isset($data['invoice_currency']);
            $currency = PostingCurrency::from($data['invoice_currency'] ?? 'USD');
            $hash = hash('sha256', json_encode([$actor->id, $supplier, $reference, $time->utc()->format('Y-m-d H:i:s'), $lines, ...(!empty($data['replaces_purchase_id']) ? [(int) $data['replaces_purchase_id']] : []), ...($native ? [$currency->value] : [])], JSON_THROW_ON_ERROR));
            if ($existing = Purchase::query()->where('submission_id', $submission)->first()) {
                if (hash_equals($existing->request_hash, $hash)) {
                    return $existing;
                }
                throw ValidationException::withMessages(['reference' => 'Submission already used with different details.']);
            }
            if ($native) {
                NativeTill::assertEnabled($settings, 'invoice_currency');
            }
            ClosedBusinessDay::ensureOpen($time->toDateString());
            $replaces = isset($data['replaces_purchase_id']) ? (int) $data['replaces_purchase_id'] : null;
            if ($replaces) {
                $original = Purchase::query()->lockForUpdate()->findOrFail($replaces);
                $void = $original->voidRecord()->first();
                if (!$void || $void->occurred_at > $time->utc()->format('Y-m-d H:i:s')
                    || Purchase::query()->where('replaces_purchase_id', $replaces)->exists()) {
                    throw ValidationException::withMessages(['replaces_purchase_id' => 'Choose a voided purchase without a replacement; date the replacement after the void.']);
                }
            }
            $referenceTaken = Purchase::query()->where('reference', $reference);
            if ($automatic && $referenceTaken->exists()) {
                throw ValidationException::withMessages(['reference' => 'This automatic reference is already in use. Reload the form for a new one.']);
            }
            if (!$automatic && $referenceTaken->where('supplier_id', $supplier)->exists()) {
                throw ValidationException::withMessages(['reference' => 'This supplier already has a purchase with that reference.']);
            }
            if (Product::query()->whereIn('id', array_column($lines, 'product_id'))->where('is_active', true)->count() !== count($lines)) {
                throw ValidationException::withMessages(['lines' => 'Choose active products.']);
            }
            $nativeTotal = array_sum(array_map(fn ($line) => $line['quantity'] * $line['unit_cost_minor'], $lines));
            $total = $nativeTotal;
            $snapshot = [];
            if ($native) {
                $quote = $this->rates->quote($currency, $time->toDateString());
                $snapshot = ['invoice_currency' => $currency->value, 'native_total_minor' => $nativeTotal, 'exchange_rate_snapshot' => $quote->snapshot()];
                $lines = array_map(function (array $line) use ($quote): array {
                    $extended = $line['quantity'] * $line['unit_cost_minor'];
                    return array_replace($line, ['unit_cost_minor' => $quote->toBaseMinor($line['unit_cost_minor']),
                        'native_unit_cost_minor' => $line['unit_cost_minor'], 'native_total_minor' => $extended, 'base_total_minor' => $quote->toBaseMinor($extended)]);
                }, $lines);
                $total = NativeTill::checkAmount(array_reduce($lines, fn (BigInteger $sum, array $line) => $sum->plus($line['base_total_minor']), BigInteger::zero()), 'lines');
            }
            $purchase = Purchase::query()->create([
                'supplier_id' => $supplier, 'replaces_purchase_id' => $replaces, 'actor_id' => $actor->id, 'reference' => $reference,
                'business_date' => $time->toDateString(), 'occurred_at' => $time->utc()->format('Y-m-d H:i:s'),
                'recorded_at' => now('UTC')->format('Y-m-d H:i:s'), 'total_minor' => $total, 'submission_id' => $submission, 'request_hash' => $hash,
            ] + $snapshot);
            $purchase->lines()->createMany($lines);
            $this->audit->handle($actor, 'purchase.posted', 'purchase', $purchase->id, $time, $settings->timezone,
                after: ['supplier_id' => $supplier, 'replaces_purchase_id' => $replaces, 'reference' => $reference, 'total_minor' => $total, 'lines' => $lines] + $snapshot);
            return $purchase;
        }, 3);
    }

    private function authorize(User $actor): void
    {
        if (!$actor->isOwner()) {
            throw new AuthorizationException;
        }
    }
}
