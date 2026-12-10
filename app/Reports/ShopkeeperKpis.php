<?php
namespace App\Reports;

use App\Enums\ShopRole;
use App\Models\{AuditEvent, CashMovement, SaleLine, StockCount, StockReceiptLine, User};
use Brick\Math\BigInteger;
use Carbon\{CarbonImmutable, WeekDay};
use Illuminate\Auth\Access\AuthorizationException;

final class ShopkeeperKpis
{
    public static function build(User $actor, string $from, string $to, CarbonImmutable $today): array
    {
        if (!$actor->is_active || $actor->role !== ShopRole::Shopkeeper) {
            throw new AuthorizationException;
        }
        $id=$actor->id;
        $sales=fn ($a,$b)=>PostedFinancials::sales($a,$b)->where('actor_id',$id);
        $saleRange=$sales($from,$to);
        $cards=[
            'Today'=>PostedFinancials::total($sales($today->toDateString(),$today->toDateString()),'total_minor'),
            'This week'=>PostedFinancials::total($sales($today->startOfWeek(WeekDay::Monday)->toDateString(),$today->toDateString()),'total_minor'),
            'This month'=>PostedFinancials::total($sales($today->startOfMonth()->toDateString(),$today->toDateString()),'total_minor'),
        ];
        $method=[];
        $product=[];
        $names=[];
        $lines=SaleLine::query()->join('sales','sales.id','=','sale_lines.sale_id')
            ->where('sales.actor_id',$id)->whereBetween('sales.business_date',[$from,$to])
            ->select('sale_lines.*','sales.payment_method')->orderBy('sale_lines.id');
        foreach ($lines->cursor() as $line) {
            $key=$line->payment_method;
            $amount=BigInteger::of($line->total_minor);
            $method[$key]=($method[$key] ?? BigInteger::zero())->plus($amount);
            $item=$product[$line->product_id] ?? ['amount'=>BigInteger::zero(),'quantity'=>BigInteger::zero()];
            $product[$line->product_id]=['amount'=>$item['amount']->plus($amount),'quantity'=>$item['quantity']->plus($line->quantity)];
            $names[$line->product_id]=$line->product_label ?? 'Product #'.$line->product_id;
        }
        $operatorCash=CashMovement::query()->join('till_days','till_days.id','=','cash_movements.till_day_id')
            ->where('cash_movements.actor_id',$id)->whereBetween('till_days.business_date',[$from,$to])
            ->select('cash_movements.amount_delta_minor')->cursor()->reduce(
                fn (BigInteger $sum,$m)=>$sum->plus($m->amount_delta_minor), BigInteger::zero());
        $receiving=StockReceiptLine::query()->join('stock_receipts','stock_receipts.id','=','stock_receipt_lines.stock_receipt_id')
            ->where('stock_receipts.actor_id',$id)->whereBetween('stock_receipts.business_date',[$from,$to])
            ->select('stock_receipt_lines.quantity')->cursor()->reduce(fn (BigInteger $sum,$line)=>$sum->plus($line->quantity), BigInteger::zero());

        return compact('cards','method','product','names','operatorCash','receiving')+[
            'salesCount'=>(clone $saleRange)->count(),
            'periodSales'=>PostedFinancials::total($saleRange,'total_minor'),
            'expense'=>PostedFinancials::total(PostedFinancials::expenses($from,$to)->where('actor_id',$id),'amount_minor'),
            'counts'=>StockCount::query()->where('actor_id',$id)->whereBetween('business_date',[$from,$to])->count(),
            'activity'=>AuditEvent::query()->where('actor_id',$id)->where('recorded_at','>=',CarbonImmutable::parse($from,$today->timezone)->startOfDay()->utc()->format('Y-m-d H:i:s'))
                ->where('recorded_at','<',CarbonImmutable::parse($to,$today->timezone)->startOfDay()->addDay()->utc()->format('Y-m-d H:i:s'))->count(),
        ];
    }
}
