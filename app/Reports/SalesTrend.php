<?php
namespace App\Reports;

use App\Enums\ShopRole;
use App\Models\User;
use Brick\Math\{BigInteger, RoundingMode};
use Carbon\{CarbonImmutable, WeekDay};
use Illuminate\Auth\Access\AuthorizationException;

final class SalesTrend
{
    public const GROUPS=['daily'=>'Daily','weekly'=>'Weekly','monthly'=>'Monthly'];

    public static function build(User $actor, string $from, string $to, CarbonImmutable $today, string $group): ?array
    {
        if (!$actor->is_active || !in_array($actor->role,[ShopRole::Owner,ShopRole::Shopkeeper],true)) {
            throw new AuthorizationException;
        }
        $group=isset(self::GROUPS[$group]) ? $group : 'daily';
        $start=CarbonImmutable::parse($from,$today->timezone)->startOfDay();
        $end=CarbonImmutable::parse($to,$today->timezone)->startOfDay();
        if ($start->diffInDays($end)>365) {
            return null;
        }

        $owner=$actor->isOwner();
        $key=fn (CarbonImmutable $date)=>match($group) {
            'weekly'=>$date->startOfWeek(WeekDay::Monday)->toDateString(),
            'monthly'=>$date->startOfMonth()->toDateString(),
            default=>$date->toDateString(),
        };
        $values=[];
        for ($day=$start;$day<=$end;$day=$day->addDay()) {
            $values[$key($day)] ??= BigInteger::zero();
        }
        $sales=PostedFinancials::sales($from,$to)->when(!$owner,fn ($q)=>$q->where('actor_id',$actor->id));
        foreach ($sales->select('business_date','total_minor')->cursor() as $row) {
            $bucket=$key(CarbonImmutable::parse($row->business_date,$today->timezone));
            $values[$bucket]=$values[$bucket]->plus($row->total_minor);
        }
        if ($owner) {
            foreach (PostedFinancials::reversals('sale',$from,$to)->select('business_date','total_minor')->cursor() as $row) {
                $bucket=$key(CarbonImmutable::parse($row->business_date,$today->timezone));
                $values[$bucket]=$values[$bucket]->minus($row->total_minor);
            }
        }

        $points=[];
        $window=[];
        foreach ($values as $day=>$amount) {
            $window[]=$amount;
            if (count($window)>3) {
                array_shift($window);
            }
            $average=count($window)===3 ? $window[0]->plus($window[1])->plus($window[2])
                ->toBigDecimal()->dividedBy(3,2,RoundingMode::HalfUp) : null;
            $date=CarbonImmutable::parse($day,$today->timezone);
            $label=match($group) {'monthly'=>$date->format('M Y'),'weekly'=>'Week of '.$date->format('M j'),default=>$date->format('M j')};
            $points[]=['date'=>$day,'label'=>$label,'amount'=>(string)$amount,'average'=>$average === null ? null : (string)$average];
        }
        return self::geometry($points)+['points'=>$points,'group'=>$group];
    }

    private static function geometry(array $points): array
    {
        $width=max(660,64+count($points)*20);
        $min=min(0.0,...array_map(fn ($p)=>(float)$p['amount'],$points));
        $max=max(0.0,...array_map(fn ($p)=>(float)$p['amount'],$points));
        if ($max===$min) {
            $max=1.0;
        }
        $height=170;
        $top=14;
        $left=75;
        $step=($width-$left-14)/max(1,count($points));
        $y=fn ($v)=>round($top+($max-$v)/($max-$min)*$height,3);
        $zero=$y(0);
        $barWidth=min(37,$step*.64);
        $marks=[];
        $line=[];
        $labelsEvery=max(1,(int)ceil(count($points)/9));
        foreach ($points as $i=>$point) {
            $x=round($left+($i+.5)*$step,3);
            $actual=(float)$point['amount'];
            $target=$y($actual);
            $marks[]=['x'=>$x,'y'=>min($zero,$target),'height'=>abs($target-$zero),'negative'=>$actual<0,
                'label'=>$i%$labelsEvery===0 || $i===count($points)-1];
            if ($point['average'] !== null) {
                $line[]=['x'=>$x,'y'=>$y((float)$point['average']),'index'=>$i];
            }
        }
        $ticks=[];
        foreach (range(0,4) as $i) {
            $value=$min+($max-$min)*$i/4;
            $ticks[]=['y'=>$y($value),'label'=>number_format($value,0,'.',',')];
        }
        return compact('width','zero','barWidth','marks','line','ticks');
    }
}
