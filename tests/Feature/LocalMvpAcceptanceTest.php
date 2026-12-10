<?php

namespace Tests\Feature;

use App\Actions\PostOpeningStock;
use App\Actions\PostOperatingExpense;
use App\Actions\PostSale;
use App\Actions\PostStockAdjustment;
use App\Actions\PostStockCount;
use App\Actions\PostStockReceipt;
use App\Actions\PostTillClose;
use App\Actions\PostTillEntry;
use App\Actions\ReversePosting;
use App\Actions\SaveProduct;
use App\Actions\UpdateShopSettings;
use App\Enums\ShopRole;
use App\Models\User;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class LocalMvpAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_shopkeeper_work_and_owner_reconciliation_share_one_local_backend(): void
    {
        $owner=User::factory()->create(['name'=>'Fixture Owner','role'=>ShopRole::Owner,'password'=>'fixture-owner-test-password']);
        $staff=User::factory()->create(['name'=>'Fixture Shopkeeper','role'=>ShopRole::Shopkeeper,'password'=>'fixture-only-test-password']);
        $this->get('/admin/login')->assertOk();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(Login::class)->fillForm(['email'=>$staff->email,'password'=>'fixture-only-test-password'])
            ->call('authenticate')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($staff);
        $this->get('/admin/owner-dashboard')->assertNotFound();

        app(UpdateShopSettings::class)->handle($owner,['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'MVP fixture']);
        $product=app(SaveProduct::class)->handle($owner,['sku'=>'MVP','name'=>'MVP fixture item','unit'=>'each',
            'sale_price_minor'=>10,'low_stock_threshold'=>5,'is_active'=>true]);
        $this->postFixture(PostOpeningStock::class,$owner,'08:00',['product_id'=>$product->id,'quantity'=>10,'unit_cost_minor'=>4]);
        $this->postFixture(PostStockReceipt::class,$staff,'08:15',['reference'=>'MVP-REC','lines'=>[['product_id'=>$product->id,'quantity'=>5,'unit_cost_minor'=>7]]]);
        $till=$this->postFixture(PostTillEntry::class,$staff,'08:20',['kind'=>'opening','amount_minor'=>100]);
        $cash=$this->postFixture(PostSale::class,$staff,'09:00',['payment_method'=>'cash','lines'=>[['product_id'=>$product->id,'quantity'=>8,'unit_price_minor'=>10]]]);
        $this->postFixture(PostSale::class,$staff,'09:05',['payment_method'=>'mobile_money','lines'=>[['product_id'=>$product->id,'quantity'=>2,'unit_price_minor'=>30]]]);
        $this->postFixture(PostTillEntry::class,$staff,'09:10',['kind'=>'deposit','amount_minor'=>50,'description'=>'Fixture deposit']);
        $this->postFixture(PostOperatingExpense::class,$staff,'09:20',['category'=>'transport','amount_minor'=>10,'description'=>'Fixture till expense','payment_source'=>'till']);
        $external=$this->postFixture(PostOperatingExpense::class,$staff,'09:30',['category'=>'food','amount_minor'=>15,'description'=>'Fixture external expense','payment_source'=>'external']);
        $count=$this->postFixture(PostStockCount::class,$staff,'10:00',['product_id'=>$product->id,'counted_quantity'=>4]);
        $this->assertSame(5,$count->expected_quantity);
        $this->assertSame(-1,$count->variance_quantity);
        $this->assertEquals(5,$product->stockMovements()->sum('quantity_delta'));
        $this->assertSame(120,$till->expectedMinor());

        filament()->auth()->logout();
        Livewire::test(Login::class)->fillForm(['email'=>$owner->email,'password'=>'fixture-owner-test-password'])
            ->call('authenticate')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($owner);
        $this->get('/admin/daily-summary?date=2026-12-09&detail=sales')->assertOk()
            ->assertSee($cash->reference)->assertSee('Expected cash: 120');
        $this->get('/admin?from=2026-12-09&to=2026-12-09')->assertOk()
            ->assertSee('Net sales: 140')->assertSee('Operating expenses: 25')->assertSee('Estimated gross profit: 90')
            ->assertSee('Estimated net profit: 65');
        $this->postFixture(PostStockAdjustment::class,$owner,'10:15',['kind'=>'count_discrepancy','stock_count_id'=>$count->id,'reason'=>'Fixture confirmed shortage']);
        $this->postFixture(ReversePosting::class,$owner,'10:30',['original_type'=>'operating_expense','original_id'=>$external->id,
            'reason'=>'Fixture expense correction','replacement'=>['category'=>'food','amount_minor'=>12,'description'=>'Fixture corrected meal','payment_source'=>'external']]);
        $close=$this->postFixture(PostTillClose::class,$staff,'17:00',['counted_amount_minor'=>115]);
        $this->assertSame(120,$close->expected_amount_minor);
        $this->assertSame(-5,$close->variance_minor);
        $this->assertEquals(4,$product->stockMovements()->sum('quantity_delta'));
        $this->assertSame(5,$count->fresh()->expected_quantity);
        $this->get('/admin/daily-summary?date=2026-12-09&detail=expenses')->assertOk()
            ->assertSee('Fixture corrected meal')->assertSee('Fixture expense correction')->assertSee('Variance: -5');
        $this->get('/admin?from=2026-12-09&to=2026-12-09')->assertOk()
            ->assertSee('Operating expenses: 22')->assertSee('Estimated net profit: 68')->assertSee('Linked adjustment posted.');
        $this->get('/admin/audit-history')->assertOk()->assertSee('Fixture confirmed shortage')->assertSee('Fixture Shopkeeper');
    }

    private function postFixture(string $operation,User $actor,string $clock,array $data): mixed
    {
        return app($operation)->handle($actor,$data+['local_time'=>'2026-12-09 '.$clock,'submission_id'=>(string)Str::uuid()]);
    }
}
