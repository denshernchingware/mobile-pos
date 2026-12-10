<?php
namespace Tests\Feature;

use App\Actions\{PostOpeningStock, PostOperatingExpense, PostSale, ReversePosting, SaveProduct, UpdateShopSettings};
use App\Enums\ShopRole;
use App\Filament\Pages\Dashboard;
use App\Models\User;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SharedDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_same_dashboard_after_login_and_staff_stats_are_actor_scoped(): void
    {
        $owner=User::factory()->create(['role'=>ShopRole::Owner,'password'=>'owner-fixture-password']);
        $amy=User::factory()->create(['role'=>ShopRole::Shopkeeper,'password'=>'shopkeeper-fixture-password']);
        $ben=User::factory()->create(['role'=>ShopRole::Shopkeeper,'password'=>'shopkeeper-fixture-password']);
        $this->get('/admin')->assertRedirect('/admin/login');
        app(UpdateShopSettings::class)->handle($owner,['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'Fixture']);
        $post=fn ($action,$actor,$time,$input)=>app($action)->handle($actor,$input+['local_time'=>$time,'submission_id'=>(string) Str::uuid()]);
        foreach ([$amy,$ben] as $index => $actor) {
            $product=app(SaveProduct::class)->handle($owner,['sku'=>'ROLE-'.$index,'name'=>['Amy receipt item','Ben receipt item'][$index],
                'unit'=>'each','sale_price_minor'=>10,'low_stock_threshold'=>0,'is_active'=>true]);
            $post(PostOpeningStock::class,$owner,'2026-12-08 07:00',['product_id'=>$product->id,'quantity'=>9,'unit_cost_minor'=>3]);
            $sale=$post(PostSale::class,$actor,'2026-12-08 08:00',['payment_method'=>['card','mobile_money'][$index],
                'lines'=>[['product_id'=>$product->id,'quantity'=>1,'unit_price_minor'=>[1137,4412][$index]]]]);
            $post(PostOperatingExpense::class,$actor,'2026-12-08 09:00',['category'=>'food','payment_source'=>'external',
                'amount_minor'=>[19,38][$index],'description'=>'fixture']);
        }
        $post(ReversePosting::class,$owner,'2026-12-09 08:00',['original_type'=>'sale','original_id'=>$sale->id,'reason'=>'Fixture reversal']);
        $selected='/admin?from=2026-12-08&to=2026-12-08';
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(Login::class)->fillForm(['email'=>$amy->email,'password'=>'shopkeeper-fixture-password'])
            ->call('authenticate')->assertHasNoFormErrors()->assertRedirect('/admin');
        $this->assertAuthenticatedAs($amy);
        $this->get($selected.'&actor='.$ben->id.'&owner=1')->assertOk()->assertSee('My recorded sales: 1137')
            ->assertSee('Card: 1137')->assertSee('Amy receipt item')->assertSee('Expenses I recorded: 19')
            ->assertSee('data-chart="tender-doughnut"',false)->assertDontSee('Ben receipt item')
            ->assertDontSee('4412')->assertDontSee('Estimated gross profit:')->assertDontSee('Unpaid supplier balances')
            ->assertDontSee('Export selected-period PDF');
        Livewire::test(Dashboard::class)->set('from','2026-12-08')->set('to','2026-12-08')
            ->assertSee('My recorded sales: 1137')->assertDontSee('4412');

        filament()->auth()->logout();
        Livewire::test(Login::class)->fillForm(['email'=>$ben->email,'password'=>'shopkeeper-fixture-password'])
            ->call('authenticate')->assertHasNoFormErrors()->assertRedirect('/admin');
        $this->assertAuthenticatedAs($ben);
        $this->get($selected)->assertOk()->assertSee('My recorded sales: 4412')
            ->assertSee('Mobile money: 4412')->assertSee('Ben receipt item')->assertSee('Expenses I recorded: 38')
            ->assertDontSee('Amy receipt item')->assertDontSee('1137');
        $this->get('/admin/owner-dashboard')->assertNotFound();

        filament()->auth()->logout();
        Livewire::test(Login::class)->fillForm(['email'=>$owner->email,'password'=>'owner-fixture-password'])
            ->call('authenticate')->assertHasNoFormErrors()->assertRedirect('/admin');
        $this->assertAuthenticatedAs($owner);
        $dashboard=$this->get($selected)->assertOk()->assertSee('Net sales: 5549')->assertSee('Estimated net profit: 5486')
            ->assertSee('Amy receipt item')->assertSee('Ben receipt item')->assertSee('Export selected-period PDF');
        $dom=\Dom\HTMLDocument::createFromString($dashboard->getContent(), LIBXML_NOERROR);
        $salesRow=$dom->querySelector('.pos-sales-cards');
        $detailsRow=$dom->querySelector('.pos-detail-cards');
        $elementChildren=fn ($row)=>array_filter(iterator_to_array($row->childNodes),fn ($node)=>$node instanceof \Dom\Element);
        $this->assertCount(3,$elementChildren($salesRow));
        $this->assertCount(4,$elementChildren($detailsRow));
        $this->assertStringNotContainsString('Trading results',$salesRow->textContent);
        $this->assertStringContainsString('Reconciliation and changes',$detailsRow->textContent);
        $this->get('/admin?from=2026-12-09&to=2026-12-09')->assertOk()->assertSee('Mobile money: -4412')
            ->assertSee('No positive tender totals to chart.')->assertDontSee('data-chart="tender-doughnut"',false);
        $this->get('/admin/owner-dashboard')->assertNotFound();
    }
}
