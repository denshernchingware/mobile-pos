<?php
namespace Tests\Feature;

use App\Actions\{PostOpeningStock, PostOperatingExpense, PostSale, PostTillClose, PostTillEntry, SaveProduct, UpdateShopSettings};
use App\Enums\ShopRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PeriodReportPdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_export_uses_selected_period_sections_and_reconciled_totals(): void
    {
        $owner=User::factory()->create(['role'=>ShopRole::Owner]);
        $staff=User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        app(UpdateShopSettings::class)->handle($owner,['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'PDF fixture']);
        $product=app(SaveProduct::class)->handle($owner,['sku'=>'REPORT','name'=>'Fixture item','unit'=>'each',
            'sale_price_minor'=>10,'low_stock_threshold'=>0,'is_active'=>true]);
        $post=fn ($action,$actor,$time,$input)=>app($action)->handle($actor,$input+['local_time'=>$time,'submission_id'=>(string) Str::uuid()]);
        $post(PostOpeningStock::class,$owner,'2026-12-08 22:00',['product_id'=>$product->id,'quantity'=>10,'unit_cost_minor'=>3]);
        $sale=['payment_method'=>'card','lines'=>[['product_id'=>$product->id,'quantity'=>2,'unit_price_minor'=>10]]];
        $post(PostSale::class,$staff,'2026-12-08 23:55',$sale);
        $post(PostSale::class,$staff,'2026-12-09 00:15',$sale);
        $post(PostTillEntry::class,$staff,'2026-12-09 07:00',['kind'=>'opening','amount_minor'=>100]);
        $post(PostOperatingExpense::class,$staff,'2026-12-09 07:10',['category'=>'transport','payment_source'=>'till','amount_minor'=>4,'description'=>'Travel']);
        $post(PostTillClose::class,$staff,'2026-12-09 16:00',['counted_amount_minor'=>95]);
        $range=['from'=>'2026-12-09','to'=>'2026-12-09'];
        $url=route('pos.reports.period',$range+['sections'=>['sales','profit','cash','stock']]);
        $this->get($url)->assertForbidden();
        $this->actingAs($staff)->get($url)->assertForbidden();
        $this->actingAs($owner)->get('/admin/period-reports?from=2026-12-09&to=2026-12-09')->assertOk()->assertSee('Download report PDF');
        $this->get('/admin?from=2026-12-09&to=2026-12-09')->assertOk()
            ->assertSee('Net sales: 20')->assertSee('Estimated net profit: 10')->assertSee('Export selected-period PDF');
        $pdf=$this->get($url)->assertOk()->assertDownload('shop-report-2026-12-09-to-2026-12-09.pdf')
            ->assertHeader('Content-Type','application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $encoded=fn ($s)=>mb_convert_encoding($s,'UTF-16BE','UTF-8');
        foreach (['Net sales: 20','Operating expenses: 4','Estimated gross profit: 14','Estimated net profit: 10',
            'Till reconciliation','Physical stock discrepancies', '95'] as $expected) {
            $this->assertStringContainsString($encoded($expected), $pdf);
        }
        $salesOnly=$this->get(route('pos.reports.period',$range+['sections'=>['sales']]))->assertOk()->getContent();
        $this->assertStringContainsString($encoded('Net sales: 20'),$salesOnly);
        $this->assertStringNotContainsString($encoded('Till reconciliation'),$salesOnly);
        $this->assertStringNotContainsString($encoded('Operating expenses:'),$salesOnly);
        $this->get(route('pos.reports.period',$range+['sections'=>['garbage']]))->assertUnprocessable();
        $this->get(route('pos.reports.period',['from'=>'2026-12-10','to'=>'2026-12-09','sections'=>['sales']]))->assertUnprocessable();
        $unknown=app(SaveProduct::class)->handle($owner,['sku'=>'UNKNOWN','name'=>'Unknown cost','unit'=>'each',
            'sale_price_minor'=>10,'low_stock_threshold'=>0,'is_active'=>true]);
        $post(PostOpeningStock::class,$owner,'2026-12-08 21:00',['product_id'=>$unknown->id,'quantity'=>2,'unit_cost_minor'=>null]);
        $post(PostSale::class,$staff,'2026-12-08 23:50',['payment_method'=>'card',
            'lines'=>[['product_id'=>$unknown->id,'quantity'=>1,'unit_price_minor'=>10]]]);
        $incomplete=$this->get(route('pos.reports.period',['from'=>'2026-12-08','to'=>'2026-12-08','sections'=>['profit']]))->assertOk()->getContent();
        $this->assertStringContainsString($encoded('Profit estimates incomplete'),$incomplete);
        $this->assertStringNotContainsString($encoded('Estimated net profit:'),$incomplete);
    }
}
