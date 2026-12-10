<?php
namespace Tests\Feature;

use App\Actions\{PostOpeningStock, PostSale, ReversePosting, SaveProduct, UpdateShopSettings};
use App\Enums\ShopRole;
use App\Models\User;
use App\Reports\SalesTrend;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SalesTrendTest extends TestCase
{
    use RefreshDatabase;

    public function test_series_uses_shop_dates_zero_fills_corrects_and_isolates_staff(): void
    {
        $owner=User::factory()->create(['role'=>ShopRole::Owner]);
        $staffA=User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        $staffB=User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        $this->travelTo(CarbonImmutable::parse('2026-12-03 12:00:00','UTC'));
        $today=CarbonImmutable::now('Africa/Harare');
        app(UpdateShopSettings::class)->handle($owner,['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'Fixture']);
        $p=app(SaveProduct::class)->handle($owner,['sku'=>'TREND','name'=>'Fixture trend product','unit'=>'each','sale_price_minor'=>10,'low_stock_threshold'=>0,'is_active'=>true]);
        $post=fn ($action,$actor,$time,$data)=>app($action)->handle($actor,$data+['local_time'=>$time,'submission_id'=>(string) Str::uuid()]);
        $post(PostOpeningStock::class,$owner,'2026-11-28 08:00',['product_id'=>$p->id,'quantity'=>9,'unit_cost_minor'=>4]);
        $sale=fn ($actor,$time,$price)=>$post(PostSale::class,$actor,$time,['payment_method'=>'card',
            'lines'=>[['product_id'=>$p->id,'quantity'=>1,'unit_price_minor'=>$price]]]);
        $original=$sale($staffA,'2026-11-29 23:55',30);
        $sale($staffB,'2026-11-30 00:03',60);
        $sale($staffA,'2026-12-01 00:02',90);
        $post(ReversePosting::class,$owner,'2026-12-02 10:00',['original_type'=>'sale','original_id'=>$original->id,'reason'=>'Fixture reversal']);
        $range=['2026-11-29','2026-12-03'];
        $daily=SalesTrend::build($owner,...[...$range,$today,'daily']);
        $this->assertSame(['30','60','90','-30','0'],array_column($daily['points'],'amount'));
        $this->assertSame([null,null,'60.00','40.00','20.00'],array_column($daily['points'],'average'));
        $this->assertSame('2026-11-29 22:03:00',\App\Models\Sale::where('total_minor',60)->firstOrFail()->occurred_at);
        $weekly=SalesTrend::build($owner,...[...$range,$today,'weekly']);
        $this->assertSame(['2026-11-23','2026-11-30'],array_column($weekly['points'],'date'));
        $this->assertSame(['30','120'],array_column($weekly['points'],'amount'));
        $monthly=SalesTrend::build($owner,...[...$range,$today,'monthly']);
        $this->assertSame(['2026-11-01','2026-12-01'],array_column($monthly['points'],'date'));
        $this->assertSame(['90','60'],array_column($monthly['points'],'amount'));
        $this->assertSame(['30','0','90','0','0'],array_column(SalesTrend::build($staffA,...[...$range,$today,'daily'])['points'],'amount'));
        $this->assertSame(['0','60','0','0','0'],array_column(SalesTrend::build($staffB,...[...$range,$today,'daily'])['points'],'amount'));
        $this->assertNull(SalesTrend::build($owner,'2024-01-01','2026-12-03',$today,'daily'));
        $this->assertCount(366,SalesTrend::build($owner,'2025-12-03','2026-12-03',$today,'daily')['points']);

        $url='/admin?from=2026-11-29&to=2026-12-03';
        $this->actingAs($staffA)->get($url.'&trendGroup=daily&actor='.$staffB->id)->assertOk()
            ->assertSee('data-chart="sales-trend"',false)->assertSee('2026-11-30: 0 USD minor units')
            ->assertDontSee('2026-11-30: 60 USD minor units')->assertDontSee('2026-12-02: -30 USD minor units');
        $this->actingAs($staffB)->get($url)->assertOk()->assertSee('2026-11-30: 60 USD minor units')
            ->assertDontSee('2026-12-01: 90 USD minor units');
        $this->actingAs($owner)->get($url)->assertOk()->assertSee('2026-12-02: -30 USD minor units')
            ->assertSee('three-period average 60.00')->assertDontSee('2026-11-29: three-period average');
        $this->get($url.'&trendGroup=weekly')->assertOk()->assertSee('2026-11-30: 120 USD minor units')
            ->assertSee('Weeks start on Monday.');
        $this->get($url.'&trendGroup=monthly')->assertOk()->assertSee('2026-12-01: 60 USD minor units');
    }
}
