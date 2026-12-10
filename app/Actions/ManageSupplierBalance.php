<?php
namespace App\Actions;

use App\Enums\PostingCurrency;
use App\Models\{Purchase, PurchaseVoid, ShopSetting, SupplierPaymentEntry, User};
use App\Support\{ClosedBusinessDay, ExchangeRates, NativeTill, ShopPostingTime};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Validation\ValidationException;

final class ManageSupplierBalance
{
    public const CHANNELS = ['cash' => 'Cash', 'ecocash' => 'EcoCash', 'bank_transfer' => 'Bank transfer', 'other' => 'Other'];

    public function __construct(private RecordAuditEvent $audit, private ExchangeRates $rates) {}

    public function handle(User $actor, array $input): SupplierPaymentEntry|PurchaseVoid
    {
        if (!$actor->isOwner()) {
            throw new AuthorizationException;
        }
        $v = Validator::make($input, [
            'operation' => ['required', 'in:pay,reverse,void'],
            'purchase_id' => ['required', 'integer', 'exists:purchases,id'],
            'local_time' => ['required', 'date_format:Y-m-d H:i'],
            'description' => ['required', 'string', 'max:250'],
            'submission_id' => ['required', 'uuid'],
            'amount_minor' => ['required_if:operation,pay', 'nullable', 'integer', 'min:1', 'max:500000000000000000'],
            'payment_source' => ['required_if:operation,pay','nullable', 'in:till,external'],
            'payment_currency' => ['nullable', 'in:USD,ZWG'],
            'payment_channel' => ['nullable', 'in:cash,ecocash,bank_transfer,other'],
            'invoice_credit_minor' => ['nullable', 'integer', 'min:1', 'max:500000000000000000'],
            'credit_reason' => ['nullable', 'string', 'max:250'],
            'payment_id' => ['required_if:operation,reverse','nullable', 'integer', 'min:1'],
            'confirm_cross_day_cash' => ['nullable', 'boolean'],
        ])->validate();
        return DB::transaction(function () use ($actor, $v) {
            $settings = ShopSetting::query()->lockForUpdate()->findOrFail(ShopSetting::ID);
            $when = ShopPostingTime::fromLocal($v['local_time'], $settings);
            $utc = $when->utc()->format('Y-m-d H:i:s');
            $day = $when->toDateString();
            $purchase = Purchase::query()->lockForUpdate()->findOrFail($v['purchase_id']);
            $operation = $v['operation'];
            $amount = isset($v['amount_minor']) ? (int) $v['amount_minor'] : null;
            $source = $v['payment_source'] ?? null;
            $reverses = isset($v['payment_id']) ? (int) $v['payment_id'] : null;
            $confirm = (bool) ($v['confirm_cross_day_cash'] ?? false);
            $reason = trim($v['description']);
            if ($reason === '') {
                throw ValidationException::withMessages(['description' => 'Enter a payment reference or correction reason.']);
            }
            $nativeInputs = isset($v['payment_currency']) || isset($v['payment_channel']) || isset($v['invoice_credit_minor']) || isset($v['credit_reason']);
            $currency = PostingCurrency::from($v['payment_currency'] ?? 'USD');
            $channel = $v['payment_channel'] ?? null;
            $creditOverride = isset($v['invoice_credit_minor']) ? (int) $v['invoice_credit_minor'] : null;
            $creditReason = trim($v['credit_reason'] ?? '');
            if ($nativeInputs && $operation !== 'pay') {
                throw ValidationException::withMessages(['payment_currency' => 'Only a new payment can specify tender details.']);
            }
            $hash = hash('sha256', json_encode([$actor->id, $purchase->id, $operation, $utc, $reason,
                $amount, $source, $reverses, $confirm, ...($nativeInputs ? [$currency->value, $channel, $creditOverride, $creditReason] : [])], JSON_THROW_ON_ERROR));
            $submission = strtolower($v['submission_id']);
            $existing = SupplierPaymentEntry::query()->where('submission_id', $submission)->first()
                ?? PurchaseVoid::query()->where('submission_id', $submission)->first();
            if ($existing) {
                if (hash_equals($existing->request_hash, $hash)) {
                    return $existing;
                }
                throw ValidationException::withMessages(['purchase_id' => 'This submission was already used with different details.']);
            }
            ClosedBusinessDay::ensureOpen($day);
            if ($purchase->occurred_at > $utc || $purchase->voidRecord()->exists()) {
                throw ValidationException::withMessages(['purchase_id' => 'Choose a posted, unvoided purchase dated no later than this entry.']);
            }
            if ($purchase->payments()->where('occurred_at', '>', $utc)->exists()) {
                throw ValidationException::withMessages(['local_time' => 'Entry cannot precede later payment activity for the purchase.']);
            }
            $base = ['purchase_id' => $purchase->id, 'actor_id' => $actor->id, 'business_date' => $day, 'occurred_at' => $utc,
                'recorded_at' => now('UTC')->format('Y-m-d H:i:s'), 'submission_id' => $submission, 'request_hash' => $hash];
            if ($operation === 'void') {
                if ($purchase->paidMinor() !== 0 || $purchase->lines()->get()->contains(fn ($line) => $purchase->receivedQuantity($line->product_id) > 0)) {
                    throw ValidationException::withMessages(['purchase_id' => 'Reverse linked payments and stock receipts before voiding this purchase.']);
                }
                $void = PurchaseVoid::query()->create($base + ['reason' => $reason]);
                $this->audit->handle($actor, 'purchase.voided', 'purchase', $purchase->id, $when, $settings->timezone,
                    before: ['reference' => $purchase->reference, 'total_minor' => $purchase->invoiceTotalMinor(), 'invoice_currency' => $purchase->invoice_currency], after: ['void_id' => $void->id], reason: $reason);
                return $void;
            }
            $native = [];
            $nativePaid = $basePaid = $amount;
            if ($operation === 'pay') {
                if ($nativeInputs || $purchase->invoice_currency !== null) {
                    NativeTill::assertEnabled($settings, 'payment_currency');
                    if (!$channel || ($source === 'till' && $channel !== 'cash')) {
                        throw ValidationException::withMessages(['payment_channel' => 'Choose a payment channel. Only physical cash may be paid from the till.']);
                    }
                    if ($purchase->invoice_currency === null && $currency === PostingCurrency::ZWG) {
                        throw ValidationException::withMessages(['payment_currency' => 'The legacy invoice has no recorded currency. Only new invoices support cross-currency allocation.']);
                    }
                    $invoiceCurrency = PostingCurrency::from($purchase->invoice_currency ?? 'USD');
                    $foreign = $currency === PostingCurrency::ZWG || $invoiceCurrency === PostingCurrency::ZWG;
                    $quote = $this->rates->quote($foreign ? PostingCurrency::ZWG : PostingCurrency::USD, $day);
                    $basePaid = $currency === PostingCurrency::ZWG ? $quote->toBaseMinor($nativePaid) : $nativePaid;
                    $defaultCredit = $currency === $invoiceCurrency ? $nativePaid : ($invoiceCurrency === PostingCurrency::ZWG
                        ? $quote->fromBaseMinor($nativePaid) : $basePaid);
                    if ($creditOverride !== null && $currency === $invoiceCurrency && $creditOverride !== $defaultCredit) {
                        throw ValidationException::withMessages(['invoice_credit_minor' => 'Same-currency payments must credit the exact amount paid.']);
                    }
                    if ($creditOverride !== null && $creditOverride !== $defaultCredit && $creditReason === '') {
                        throw ValidationException::withMessages(['credit_reason' => 'Explain the supplier-confirmed credit difference.']);
                    }
                    if ($channel !== 'cash' && $purchase->payments()->where('payment_channel', $channel)->whereNull('reverses_id')
                        ->whereRaw('LOWER(description) = ?', [strtolower($reason)])
                        ->whereNotIn('id', SupplierPaymentEntry::query()->whereNotNull('reverses_id')->select('reverses_id'))->exists()) {
                        throw ValidationException::withMessages(['description' => 'This payment reference is already recorded for the invoice and channel.']);
                    }
                    $amount = $creditOverride ?? $defaultCredit;
                    if ($amount <= 0) {
                        throw ValidationException::withMessages(['amount_minor' => 'The payment converts to zero invoice credit.']);
                    }
                    $native = ['payment_currency' => $currency->value, 'payment_channel' => $channel, 'native_amount_delta_minor' => $nativePaid,
                        'base_amount_delta_minor' => $basePaid, 'suggested_invoice_credit_minor' => $defaultCredit, 'credit_reason' => $creditReason ?: null, 'exchange_rate_snapshot' => $quote->snapshot()];
                }
                if ($amount > $purchase->outstandingMinor()) {
                    throw ValidationException::withMessages(['amount_minor' => 'Payment cannot exceed the outstanding balance.']);
                }
                $reverses = null;
            } else {
                $original = $purchase->payments()->find($reverses);
                if (!$original || $original->amount_delta_minor <= 0 || $original->occurred_at > $utc
                    || $purchase->payments()->where('reverses_id', $reverses)->exists()) {
                    throw ValidationException::withMessages(['payment_id' => 'Choose an eligible, unreversed payment on this purchase.']);
                }
                $source = $original->payment_source;
                $amount = -$original->amount_delta_minor;
                $nativePaid = -($original->native_amount_delta_minor ?? $original->amount_delta_minor);
                $basePaid = -($original->base_amount_delta_minor ?? $original->amount_delta_minor);
                if ($original->payment_currency !== null) {
                    $currency = PostingCurrency::from($original->payment_currency);
                    if ($currency === PostingCurrency::ZWG) {
                        NativeTill::assertEnabled($settings, 'payment_id');
                    }
                    $native = ['payment_currency' => $currency->value, 'payment_channel' => $original->payment_channel,
                        'native_amount_delta_minor' => $nativePaid, 'base_amount_delta_minor' => $basePaid,
                        'suggested_invoice_credit_minor' => $original->suggested_invoice_credit_minor === null ? null : -$original->suggested_invoice_credit_minor,
                        'credit_reason' => $original->credit_reason, 'exchange_rate_snapshot' => $original->exchange_rate_snapshot];
                }
                if ($source === 'till' && $original->business_date !== $day && !$confirm) {
                    throw ValidationException::withMessages(['confirm_cross_day_cash' => 'Confirm the reversal is not already reflected in the current opening count.']);
                }
            }
            $till = $source === 'till' ? PostTillEntry::requireOpenTill($day, $utc) : null;
            if ($till && $currency === PostingCurrency::ZWG && $till->opening_zwg_minor === null) {
                throw ValidationException::withMessages(['payment_currency' => 'Record a ZiG opening count before using ZiG till cash.']);
            }
            if ($till && $nativePaid > 0 && $till->expectedFor($currency) < $nativePaid) {
                throw ValidationException::withMessages(['amount_minor' => 'Till payment exceeds the expected cash in the till.']);
            }
            $entry = SupplierPaymentEntry::query()->create($base + ['reverses_id' => $reverses,
                'amount_delta_minor' => $amount, 'payment_source' => $source, 'description' => $reason] + $native);
            if ($till) {
                $till->movements()->create([
                    'actor_id' => $actor->id, 'occurred_at' => $utc, 'recorded_at' => $entry->recorded_at,
                    'kind' => $reverses ? 'supplier_payment_reversal' : 'supplier_payment',
                    'source_type' => 'supplier_payment', 'source_id' => $entry->id,
                    'amount_delta_minor' => -$basePaid, 'description' => $reason,
                ] + ($currency === PostingCurrency::ZWG ? ['currency' => $currency->value, 'native_amount_delta_minor' => -$nativePaid,
                    'exchange_rate_snapshot' => $entry->exchange_rate_snapshot] : []));
            }
            $this->audit->handle($actor, $reverses ? 'supplier_payment.reversed' : 'supplier_payment.recorded', 'supplier_payment', $entry->id,
                $when, $settings->timezone, after: ['purchase_id' => $purchase->id, 'amount_delta_minor' => $amount, 'payment_source' => $source,
                    'reverses_id' => $reverses, 'till_day_id' => $till?->id] + $native, reason: $reason);
            return $entry;
        }, 3);
    }
}
