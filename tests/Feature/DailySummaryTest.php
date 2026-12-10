<?php

namespace Tests\Feature;

use App\Actions\PostOpeningStock;
use App\Actions\PostOperatingExpense;
use App\Actions\PostSale;
use App\Actions\PostTillClose;
use App\Actions\PostTillEntry;
use App\Actions\ReversePosting;
use App\Actions\UpdateShopSettings;
use App\Enums\ShopRole;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DailySummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_date_details_show_shopkeeper_sales_signed_reversals_and_closed_cash_snapshot(): void
    {
        $owner = User::factory()->create(['role' => ShopRole::Owner]);
        $staff = User::factory()->create(['role' => ShopRole::Shopkeeper]);
        app(UpdateShopSettings::class)->handle($owner,['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'Fixture']);
        $product = Product::create(['sku'=>'DAY','name'=>'Fixture product','unit'=>'each','sale_price_minor'=>10,'low_stock_threshold'=>0,'is_active'=>true]);
        app(PostOpeningStock::class)->handle($owner,['product_id'=>$product->id,'quantity'=>20,'unit_cost_minor'=>4,
            'local_time'=>'2026-12-08 08:00','submission_id'=>(string)Str::uuid()]);
        $till = app(PostTillEntry::class);
        $till->handle($staff,['kind'=>'opening','amount_minor'=>100,'local_time'=>'2026-12-08 08:00','submission_id'=>(string)Str::uuid()]);
        $sale = app(PostSale::class)->handle($staff,['payment_method'=>'cash','local_time'=>'2026-12-08 09:00','submission_id'=>(string)Str::uuid(),
            'lines'=>[['product_id'=>$product->id,'quantity'=>8,'unit_price_minor'=>10]]]);
        app(PostOperatingExpense::class)->handle($staff,['category'=>'transport','payment_source'=>'till','amount_minor'=>10,
            'description'=>'Fixture expense','local_time'=>'2026-12-08 10:00','submission_id'=>(string)Str::uuid()]);
        app(PostTillClose::class)->handle($staff,['counted_amount_minor'=>167,'local_time'=>'2026-12-08 17:00','submission_id'=>(string)Str::uuid()]);
        $till->handle($staff,['kind'=>'opening','amount_minor'=>90,'local_time'=>'2026-12-09 08:00','submission_id'=>(string)Str::uuid()]);
        app(ReversePosting::class)->handle($owner,['original_type'=>'sale','original_id'=>$sale->id,'confirm_cross_day_cash'=>true,
            'reason'=>'Wrong earlier sale','local_time'=>'2026-12-09 09:00','submission_id'=>(string)Str::uuid()]);
        app(PostSale::class)->handle($staff,['payment_method'=>'mobile_money','local_time'=>'2026-12-09 10:00','submission_id'=>(string)Str::uuid(),
            'lines'=>[['product_id'=>$product->id,'quantity'=>6,'unit_price_minor'=>10]]]);

        $this->actingAs($owner)->get('/admin/daily-summary?date=2026-12-08')->assertOk()
            ->assertSee('Expected cash: 170')->assertSee('Counted cash: 167')->assertSee('Variance: -3')
            ->assertSee('date=2026-12-08&amp;detail=sales', false);
        $this->get('/admin/daily-summary?date=2026-12-08&detail=sales')->assertOk()->assertSee($sale->reference);
        $this->get('/admin/daily-summary?date=2026-12-08&detail=expenses')->assertOk()->assertSee('Fixture expense');
        $this->get('/admin/daily-summary?date=2026-12-08&detail=till')->assertOk()->assertSee('Opening count');
        $this->get('/admin/daily-summary?date=2026-12-09&detail=sales')->assertOk()->assertSee('-20')->assertSee('Wrong earlier sale');
        $this->get('/admin/daily-summary?date=2026-12-07&detail=till')->assertOk()->assertSee('No till opened for this date.');
        $this->get('/admin/daily-summary?date=2026-13-99')->assertOk()->assertSee('Choose a valid');
        $this->actingAs($staff)->get('/admin/daily-summary?date=2026-12-08&detail=sales')->assertForbidden();
    }
}
