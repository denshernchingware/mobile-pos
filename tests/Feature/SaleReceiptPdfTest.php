<?php
namespace Tests\Feature;

use App\Actions\{PostOpeningStock, PostSale, ReversePosting, SaveProduct, UpdateShopSettings};
use App\Enums\ShopRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SaleReceiptPdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_receipt_download_is_scoped_and_survives_catalog_edits_and_reversal(): void
    {
        $owner=User::factory()->create(['role'=>ShopRole::Owner]);
        $staff=User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        $other=User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        $inactive=User::factory()->create(['role'=>ShopRole::Owner,'is_active'=>false]);
        app(UpdateShopSettings::class)->handle($owner,['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'Fixture shop']);
        $product=app(SaveProduct::class)->handle($owner,['sku'=>'PDF','name'=>'Original item','unit'=>'each','sale_price_minor'=>10,'low_stock_threshold'=>0,'is_active'=>true]);
        $base=['local_time'=>'2026-12-09 08:00','submission_id'=>(string) Str::uuid()];
        app(PostOpeningStock::class)->handle($owner,$base+['product_id'=>$product->id,'quantity'=>4,'unit_cost_minor'=>3]);
        $sale=app(PostSale::class)->handle($staff,array_replace($base,['local_time'=>'2026-12-09 08:10','submission_id'=>(string) Str::uuid(),
            'payment_method'=>'card','lines'=>[['product_id'=>$product->id,'quantity'=>2,'unit_price_minor'=>10]]]));
        $product->update(['name'=>'Later catalog name']);
        $url=route('pos.sales.receipt',$sale->id);
        $this->get($url)->assertForbidden();
        $this->actingAs($inactive)->get($url)->assertForbidden();
        $this->actingAs($other)->get($url)->assertNotFound();
        $response=$this->actingAs($staff)->get($url)->assertOk()->assertDownload($sale->reference.'.pdf')
            ->assertHeader('Content-Type','application/pdf');
        $pdf=$response->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString(mb_convert_encoding('Original item', 'UTF-16BE', 'UTF-8'), $pdf);
        $this->assertStringContainsString(mb_convert_encoding('Fixture shop', 'UTF-16BE', 'UTF-8'), $pdf);
        $this->assertStringContainsString(mb_convert_encoding('Card', 'UTF-16BE', 'UTF-8'), $pdf);
        $this->assertStringNotContainsString(mb_convert_encoding('Later catalog name', 'UTF-16BE', 'UTF-8'), $pdf);
        $this->assertSame('Original item',$sale->lines()->sole()->product_label);
        $this->assertSame(20,$sale->total_minor);
        $this->assertSame('Fixture shop',$sale->receipt_label);
        app(ReversePosting::class)->handle($owner,array_replace($base,['local_time'=>'2026-12-09 08:30','submission_id'=>(string) Str::uuid(),
            'original_type'=>'sale','original_id'=>$sale->id,'reason'=>'Fixture reversal']));
        $reversed=$this->actingAs($owner)->get($url)->assertOk()->assertDownload($sale->reference.'.pdf')->getContent();
        $this->assertNotSame($pdf,$reversed);
        $this->assertStringStartsWith('%PDF-',$reversed);
        $this->assertStringContainsString(mb_convert_encoding('REVERSED', 'UTF-16BE', 'UTF-8'), $reversed);
        $this->get('/admin/daily-summary?date=2026-12-09&detail=sales')->assertOk()->assertSee($url);
    }
}
