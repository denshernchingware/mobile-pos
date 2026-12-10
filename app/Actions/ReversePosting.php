<?php

namespace App\Actions;

use App\Enums\PostingCurrency;
use App\Models\CashMovement;
use App\Models\InventoryMovement;
use App\Models\OperatingExpense;
use App\Models\PostingReversal;
use App\Models\Product;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\StockReceipt;
use App\Models\User;
use App\Support\ClosedBusinessDay;
use App\Support\InventoryValuation;
use App\Support\NativeTill;
use App\Support\ShopPostingTime;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ReversePosting
{
    public const TYPES = ['sale' => 'Sale', 'stock_receipt' => 'Stock receipt', 'operating_expense' => 'Paid expense'];

    public function __construct(private RecordAuditEvent $audit) {}

    public function handle(User $actor, array $input): PostingReversal
    {
        if (!$actor->isOwner()) {
            throw new AuthorizationException;
        }

        $data = Validator::make($input, [
            'original_type'=>['required','in:sale,stock_receipt,operating_expense'],
            'original_id'=>['required','integer','min:1'],
            'submission_id'=>['required','uuid'],
            'local_time'=>['required','date_format:Y-m-d H:i'],
            'reason'=>['required','string','max:500'],
            'confirm_cross_day_cash'=>['nullable','boolean'],
            'replacement'=>['nullable','array'],
        ])->validate();

        return DB::transaction(function () use ($actor,$data): PostingReversal {
            $settings = ShopSetting::query()->lockForUpdate()->findOrFail(ShopSetting::ID);
            $occurred = ShopPostingTime::fromLocal($data['local_time'],$settings);
            $day = $occurred->toDateString();
            $utc = $occurred->utc()->format('Y-m-d H:i:s');
            $kind = $data['original_type'];
            $originalId = (int) $data['original_id'];
            $reason = trim($data['reason']);
            if ($reason === '') {
                throw ValidationException::withMessages(['reason' => 'Explain why the original record needs correction.']);
            }
            $replacementData = $data['replacement'] ?? null;
            $hash = hash('sha256',json_encode([$actor->id,$kind,$originalId,$reason,$utc,$replacementData,
                (bool)($data['confirm_cross_day_cash'] ?? false)], JSON_THROW_ON_ERROR));
            $submission = strtolower($data['submission_id']);
            if ($existing = PostingReversal::query()->where('submission_id',$submission)->first()) {
                if (hash_equals($existing->request_hash,$hash)) {
                    return $existing;
                }
                throw ValidationException::withMessages(['original_id'=>'This submission already exists with different correction details.']);
            }

            ClosedBusinessDay::ensureOpen($day);
            $model = match ($kind) {
                'sale' => Sale::class, 'stock_receipt' => StockReceipt::class, 'operating_expense' => OperatingExpense::class,
            };
            $original = $model::query()->lockForUpdate()->find($originalId);
            if (!$original || $original->occurred_at > $utc
                || PostingReversal::query()->where('original_type',$kind)->where('original_id',$originalId)->exists()) {
                throw ValidationException::withMessages(['original_id'=>'Choose an existing, uncorrected posting dated on or before the correction.']);
            }

            $movements = $kind === 'operating_expense' ? collect() : InventoryMovement::query()->where('source_type',$kind)
                ->where('source_id',$originalId)->orderBy('product_id')->get();
            if ($kind !== 'operating_expense' && $movements->isEmpty()) {
                throw ValidationException::withMessages(['original_id'=>'This posting has no linked stock movements to reverse.']);
            }
            if ($movements->isNotEmpty()) {
                Product::query()->whereIn('id',$movements->pluck('product_id'))->orderBy('id')->lockForUpdate()->get();
            }
            foreach ($movements as $movement) {
                $productMovements = InventoryMovement::query()->where('product_id',$movement->product_id);
                if ((clone $productMovements)->where('occurred_at','>',$utc)->exists()) {
                    throw ValidationException::withMessages(['local_time'=>'Correction time cannot precede later inventory activity.']);
                }
                if ($kind === 'stock_receipt') {
                    $valuation = InventoryValuation::forProduct($movement->product_id);
                    if ((clone $productMovements)->where('id','>',$movement->id)->where('quantity_delta','<',0)->exists()
                        || $valuation['quantity'] < $movement->quantity_delta
                        || ($valuation['value_minor'] !== null && $valuation['value_minor'] < $movement->value_delta_minor)) {
                        throw ValidationException::withMessages(['original_id'=>'Some received stock may already have been used. Review the inventory and use a supported adjustment instead.']);
                    }
                }
            }

            $cash = CashMovement::query()->where('source_type',$kind)->where('source_id',$originalId)->first();
            if ($cash && $original->business_date !== $day && empty($data['confirm_cross_day_cash'])) {
                throw ValidationException::withMessages(['confirm_cross_day_cash'=>'Confirm the cash effect is not already reflected in the current opening count.']);
            }
            $till = $cash ? PostTillEntry::requireOpenTill($day,$utc) : null;
            $nativeCash = [];
            if ($cash?->currency === PostingCurrency::ZWG->value) {
                NativeTill::assertEnabled($settings, 'original_id');
                if ($till->opening_zwg_minor === null) {
                    throw ValidationException::withMessages(['original_id' => 'The correction day must have a ZiG opening count.']);
                }
                if ($cash->native_amount_delta_minor === null || $cash->exchange_rate_snapshot === null) {
                    throw new \LogicException('A ZiG cash reversal requires the original native cash and rate snapshot.');
                }
                $nativeCash = ['currency'=>$cash->currency, 'native_amount_delta_minor'=>-$cash->native_amount_delta_minor,
                    'exchange_rate_snapshot'=>$cash->exchange_rate_snapshot];
            }
            $common = ['actor_id'=>$actor->id,'occurred_at'=>$utc,'recorded_at'=>now('UTC')->format('Y-m-d H:i:s')];
            $reversalType = $kind.'_reversal';

            // Source movements must exist before posting a replacement that relies on restored stock.
            $reversalId = DB::table('posting_reversals')->insertGetId($common + [
                'business_date'=>$day,'original_type'=>$kind,'original_id'=>$originalId,'submission_id'=>$submission,'request_hash'=>$hash,
                'total_minor'=>match($kind) {'sale'=>$original->total_minor,'operating_expense'=>$original->amount_minor,default=>null},
                'cost_minor'=>$kind === 'sale' ? $original->cost_minor : null,'reason'=>$reason,
            ]);
            foreach ($movements as $movement) {
                InventoryMovement::query()->create($common + ['business_date'=>$day,'product_id'=>$movement->product_id,
                    'source_type'=>$reversalType,'source_id'=>$reversalId,'quantity_delta'=>-$movement->quantity_delta,
                    'value_delta_minor'=>$movement->value_delta_minor === null ? null : -$movement->value_delta_minor]);
            }

            if ($till) {
                $till->movements()->create($common + ['kind'=>$reversalType,'source_type'=>$reversalType,'source_id'=>$reversalId,
                    'amount_delta_minor'=>-$cash->amount_delta_minor, 'description'=>'Reversal of movement #'.$cash->id] + $nativeCash);
            }

            if ($replacementData !== null) {
                $replacementInput = ['submission_id'=>$submission,'local_time'=>$data['local_time']] + $replacementData;
                if ($kind === 'sale' && $original->tender_currency !== null) {
                    $replacementInput['tender_currency'] ??= $original->tender_currency;
                    $replacementInput['payment_method'] ??= $original->payment_method->value;
                }
                if ($kind === 'operating_expense' && $original->payment_currency !== null) {
                    $replacementInput['payment_currency'] ??= $original->payment_currency;
                    $replacementInput['payment_channel'] ??= $original->payment_channel;
                    $replacementInput['payment_source'] ??= $original->payment_source;
                }
                if ($kind === 'stock_receipt') {
                    if ($original->purchase_id) {
                        $replacementInput['purchase_id'] = $original->purchase_id;
                    }
                    if ($original->cost_currency !== null) {
                        $replacementInput['cost_currency'] = $original->cost_currency;
                    }
                }
                try {
                    $replacement = match ($kind) {
                    'sale'=>app(PostSale::class)->replace($actor,$replacementInput,$original),
                    'stock_receipt'=>app(PostStockReceipt::class)->handle($actor,$replacementInput),
                    'operating_expense'=>app(PostOperatingExpense::class)->handle($actor,$replacementInput),
                };
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(
                        fn ($errors, $key) => ['replacement.'.$key => $errors],
                    )->all());
                }
                // Complete the link within the initial posting transaction, never after posting.
                DB::table('posting_reversals')->where('id',$reversalId)->update(['replacement_id'=>$replacement->id]);
            }
            $reversal = PostingReversal::query()->findOrFail($reversalId);
            $this->audit->handle($actor,$reversalType.'.posted','posting_reversal',$reversalId,$occurred,$settings->timezone,
                before: ['original_type'=>$kind,'original_id'=>$originalId,'total_minor'=>$reversal->total_minor],
                after: ['replacement_id'=>$reversal->replacement_id,'stock_movement_count'=>$movements->count(),'cash_delta_minor'=>$cash ? -$cash->amount_delta_minor : null] + $nativeCash,reason:$reason);

            return $reversal;
        }, 3);
    }
}
