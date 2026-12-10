<?php

namespace Tests\Feature;

use App\Actions\PostOpeningStock;
use App\Actions\PostOperatingExpense;
use App\Actions\PostSale;
use App\Actions\PostStockCount;
use App\Actions\ReversePosting;
use App\Actions\UpdateShopSettings;
use App\Enums\ShopRole;
use App\Models\Product;
use App\Models\User;
use App\Reports\OwnerKpis;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OwnerKpisTest extends TestCase
{
    use RefreshDatabase;

    private function product(User $owner,string $sku,?int $cost): Product
    {
        $p=Product::create(['sku'=>$sku,'name'=>$sku.' fixture','unit'=>'each','sale_price_minor'=>10,'low_stock_threshold'=>3,'is_active'=>true]);
        app(PostOpeningStock::class)->handle($owner,['product_id'=>$p->id,'quantity'=>5,'unit_cost_minor'=>$cost,
            'local_time'=>'2026-11-29 08:00','submission_id'=>(string)Str::uuid()]);

        return $p;
    }

    private function sale(User $actor,Product $p,string $local,int $qty=1,int $price=10): \App\Models\Sale
    {
        return app(PostSale::class)->handle($actor,['payment_method'=>'mobile_money','local_time'=>$local,'submission_id'=>(string)Str::uuid(),
            'lines'=>[['product_id'=>$p->id,'quantity'=>$qty,'unit_price_minor'=>$price]]]);
    }

    public function test_kpi_profit_uses_frozen_cost_and_includes_shop_timezone_boundaries_and_reversals(): void
    {
        $owner=User::factory()->create(['role'=>ShopRole::Owner]);
        $staff=User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        app(UpdateShopSettings::class)->handle($owner,['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'Fixture']);
        $p=$this->product($owner,'KNOWN',5);
        $this->travelTo(CarbonImmutable::parse('2026-11-30 22:05:00','UTC')); // December 1 in the shop.
        $this->sale($staff,$p,'2026-11-29 23:59');
        $earlier=$this->sale($staff,$p,'2026-11-30 23:59');
        $this->sale($staff,$p,'2026-12-01 00:01',2);
        app(PostOperatingExpense::class)->handle($staff,['category'=>'food','amount_minor'=>3,'description'=>'Fixture meal',
            'payment_source'=>'external','local_time'=>'2026-12-01 00:02','submission_id'=>(string)Str::uuid()]);
        $p->update(['sale_price_minor'=>999]);
        app(PostStockCount::class)->handle($staff,['product_id'=>$p->id,'counted_quantity'=>0,'local_time'=>'2026-12-01 00:03','submission_id'=>(string)Str::uuid()]);

        $this->actingAs($owner)->get('/admin?from=2026-12-01&to=2026-12-01')->assertOk()
            ->assertSee('Estimated gross profit: 10')->assertSee('Estimated net profit: 7')
            ->assertSee('Mobile money: 20')->assertSee('2 net units, 20 net sales.')
            ->assertSee('KNOWN fixture (KNOWN): 1 recorded, threshold 3.')
            ->assertSee('expected 1, counted 0, difference -1')->assertSee('date=2026-12-01');
        $today=CarbonImmutable::now('Africa/Harare');
        $kpis=OwnerKpis::build('2026-12-01','2026-12-01',$today);
        $this->assertSame(['Today'=>'20','This week'=>'30','This month'=>'20'],array_map('strval',$kpis['cards']));
        app(ReversePosting::class)->handle($owner,['original_type'=>'sale','original_id'=>$earlier->id,'reason'=>'Fixture correction',
            'local_time'=>'2026-12-01 00:04','submission_id'=>(string)Str::uuid()]);
        $kpis=OwnerKpis::build('2026-12-01','2026-12-01',$today);
        $this->assertSame('10',(string)$kpis['periodSales']);
        $this->assertSame('5',(string)$kpis['gross']);
        $this->assertSame('2',(string)$kpis['net']);
        $this->assertSame('10',(string)$kpis['method']['mobile_money']);
        $this->actingAs($staff)->get('/admin/owner-dashboard')->assertNotFound();
    }

    public function test_unknown_cost_is_incomplete_not_zero_profit_or_stock_value(): void
    {
        $owner=User::factory()->create(['role'=>ShopRole::Owner]);
        app(UpdateShopSettings::class)->handle($owner,['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'Fixture']);
        $p=$this->product($owner,'UNKNOWN',null);
        $sale=$this->sale($owner,$p,'2026-12-09 09:00');

        $this->actingAs($owner)->get('/admin?from=2026-12-09&to=2026-12-09')->assertOk()
            ->assertSee('Profit estimates incomplete: 1 sale record')->assertDontSee('Estimated gross profit:')
            ->assertSee('Inventory valuation incomplete')->assertSee('Missing valuation: UNKNOWN');
        app(ReversePosting::class)->handle($owner,['original_type'=>'sale','original_id'=>$sale->id,'reason'=>'Canceled',
            'local_time'=>'2026-12-09 10:00','submission_id'=>(string)Str::uuid()]);
        $kpis=OwnerKpis::build('2026-12-09','2026-12-09',CarbonImmutable::now('Africa/Harare'));
        $this->assertSame(0,$kpis['unknown']);
        $this->assertSame('0',(string)$kpis['gross']);
        $this->assertNotEmpty($kpis['missingValue']);
    }
}
