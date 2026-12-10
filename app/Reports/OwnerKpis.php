<?php

namespace App\Reports;

use App\Models\AuditEvent;
use App\Models\OpeningStockEntry;
use App\Models\PostingReversal;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\StockAdjustment;
use App\Models\StockCount;
use App\Support\InventoryValuation;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Carbon\WeekDay;

final class OwnerKpis
{
    public static function build(string $from, string $to, CarbonImmutable $today): array
    {
        $periodSales=PostedFinancials::netSales($from,$to);
        $expense=PostedFinancials::netExpenses($from,$to);
        $saleRange=PostedFinancials::sales($from,$to);
        $saleReversals=PostedFinancials::reversals('sale',$from,$to);
        $cost=PostedFinancials::total(clone $saleRange,'cost_minor')->minus(PostedFinancials::total(clone $saleReversals,'cost_minor'));
        $unknownSales=(clone $saleRange)->whereNull('cost_minor')->pluck('id');
        $unknownReversals=(clone $saleReversals)->whereNull('cost_minor')->pluck('original_id');
        // A fully canceled unknown-cost sale in the same selected period has no remaining cost effect.
        $unknown=$unknownSales->diff($unknownReversals)->merge($unknownReversals->diff($unknownSales))->unique()->count();
        $gross=$unknown ? null : $periodSales->minus($cost);
        $method=[];
        $product=[];
        $postings=SaleLine::query()->join('sales','sale_lines.sale_id','=','sales.id')
            ->whereBetween('sales.business_date',[$from,$to])->selectRaw('sale_lines.product_id, sale_lines.quantity, sale_lines.total_minor, sales.payment_method, 1 AS direction');
        $reversed=SaleLine::query()->join('sales','sale_lines.sale_id','=','sales.id')
            ->join('posting_reversals',function ($join) {
                $join->on('posting_reversals.original_id','=','sales.id')->where('posting_reversals.original_type','=','sale');
            })->whereBetween('posting_reversals.business_date',[$from,$to])
            ->selectRaw('sale_lines.product_id, sale_lines.quantity, sale_lines.total_minor, sales.payment_method, -1 AS direction');

        foreach ($postings->unionAll($reversed)->cursor() as $line) {
            $direction=(int)$line->direction;
            $amount=BigInteger::of($line->total_minor)->multipliedBy($direction);
            $key=$line->payment_method;
            $method[$key]=($method[$key] ?? BigInteger::zero())->plus($amount);
            $item=$product[$line->product_id] ?? ['amount'=>BigInteger::zero(),'quantity'=>BigInteger::zero()];
            $item['amount']=$item['amount']->plus($amount);
            $item['quantity']=$item['quantity']->plus(BigInteger::of($line->quantity)->multipliedBy($direction));
            $product[$line->product_id]=$item;
        }

        $cards=[
            'Today'=>PostedFinancials::netSales($today->toDateString(),$today->toDateString()),
            'This week'=>PostedFinancials::netSales($today->startOfWeek(WeekDay::Monday)->toDateString(),$today->toDateString()),
            'This month'=>PostedFinancials::netSales($today->startOfMonth()->toDateString(),$today->toDateString()),
        ];
        $inventory=BigInteger::zero();
        $low=[];
        $unopened=0;
        $missingValue=[];
        $opened=OpeningStockEntry::query()->pluck('product_id')->flip();
        $names=[];
        foreach (Product::query()->orderBy('name')->cursor() as $p) {
            $names[$p->id]="$p->name ($p->sku)";
            if (!$opened->has($p->id)) {
                $unopened += (int)$p->is_active;
                continue;
            }
            $valuation=InventoryValuation::forProduct($p->id);
            if ($valuation['quantity'] > 0) {
                if ($valuation['value_minor'] === null) {
                    $missingValue[]=$names[$p->id];
                } else {
                    $inventory=$inventory->plus($valuation['value_minor']);
                }
            }
            if ($p->is_active && $valuation['quantity'] <= $p->low_stock_threshold) {
                $low[]=['name'=>$names[$p->id],'quantity'=>$valuation['quantity'],'threshold'=>$p->low_stock_threshold];
            }
        }

        $adjusted=StockAdjustment::query()->whereNotNull('stock_count_id')->pluck('stock_count_id');
        $counts=StockCount::query()->with(['product','actor'])->whereBetween('business_date',[$from,$to])
            ->where('variance_quantity','!=',0)->orderByDesc('occurred_at')->orderByDesc('id')->limit(25)->get();
        $recordedFrom = CarbonImmutable::parse($from, $today->timezone)->startOfDay()->utc()->format('Y-m-d H:i:s');
        $recordedUntil = CarbonImmutable::parse($to, $today->timezone)->startOfDay()->addDay()->utc()->format('Y-m-d H:i:s');
        $activity=AuditEvent::query()->with('actor')->where('recorded_at','>=',$recordedFrom)->where('recorded_at','<',$recordedUntil)
            ->latest('id')->limit(25)->get();

        $till = \App\Models\TillDay::query()->with('close')->where('business_date', $today->toDateString())->first();
        $currentTill = $till?->close?->expected_amount_minor ?? $till?->expectedMinor();

        return compact('periodSales','expense','cost','unknown','gross','method','product','cards','inventory','low',
            'unopened','missingValue','names','adjusted','counts','activity','currentTill') + ['net'=>$gross?->minus($expense)];
    }
}
