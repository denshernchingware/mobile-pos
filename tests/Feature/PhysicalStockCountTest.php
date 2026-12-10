<?php

namespace Tests\Feature;

use App\Actions\PostOpeningStock;
use App\Actions\PostSale;
use App\Actions\PostStockCount;
use App\Actions\PostStockReceipt;
use App\Actions\UpdateShopSettings;
use App\Enums\ShopRole;
use App\Filament\Pages\PhysicalStockCount;
use App\Models\Product;
use App\Models\StockCount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class PhysicalStockCountTest extends TestCase
{
    use RefreshDatabase;

    public function test_count_uses_as_of_quantity_without_changing_stock_and_survives_later_sales(): void
    {
        $owner = User::factory()->create(['role'=>ShopRole::Owner]);
        $staff = User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        app(UpdateShopSettings::class)->handle($owner,['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'Fixture']);
        $product = Product::create(['sku'=>'COUNT','name'=>'Count fixture','unit'=>'each','sale_price_minor'=>10,
            'low_stock_threshold'=>0,'is_active'=>true]);
        app(PostOpeningStock::class)->handle($owner,['product_id'=>$product->id,'quantity'=>13,'unit_cost_minor'=>4,
            'local_time'=>'2026-12-09 08:00','submission_id'=>(string) Str::uuid()]);
        app(PostStockReceipt::class)->handle($staff,['reference'=>'Later receipt','local_time'=>'2026-12-09 11:00',
            'submission_id'=>(string) Str::uuid(),'lines'=>[['product_id'=>$product->id,'quantity'=>5,'unit_cost_minor'=>4]]]);
        $this->actingAs($staff)->get('/admin/physical-stock-count')->assertOk();
        $panel=Livewire::test(PhysicalStockCount::class);
        $data=['product_id'=>$product->id,'counted_quantity'=>12,'local_time'=>'2026-12-09 10:00',
            'submission_id'=>$panel->get('submissionId')];
        $panel->fillForm(collect($data)->except('submission_id')->all())->call('save')->assertHasNoFormErrors();
        $count=app(PostStockCount::class)->handle($staff,$data);
        $this->assertSame(13,$count->expected_quantity);
        $this->assertSame(-1,$count->variance_quantity);
        $this->assertEquals(18,$product->stockMovements()->sum('quantity_delta'));
        $this->assertDatabaseCount('inventory_movements',2);
        $this->assertDatabaseCount('stock_counts',1);
        $this->assertDatabaseHas('audit_events',['subject_id'=>$count->id,'actor_id'=>$staff->id,'action'=>'inventory.counted']);

        app(PostSale::class)->handle($staff,['payment_method'=>'mobile_money','local_time'=>'2026-12-09 12:00',
            'submission_id'=>(string) Str::uuid(),'lines'=>[['product_id'=>$product->id,'quantity'=>2,'unit_price_minor'=>10]]]);
        $this->assertEquals(16,$product->stockMovements()->sum('quantity_delta'));
        $this->assertSame(13,$count->fresh()->expected_quantity);
        $this->get('/admin/physical-stock-count')->assertOk()->assertSee('expected 13, counted 12, difference -1');
    }
}
