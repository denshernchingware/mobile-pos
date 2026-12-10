<?php
namespace Tests\Feature;

use App\Actions\{ManageSupplierBalance, PostTillEntry, RecordPurchase, SaveProduct, UpdateShopSettings};
use App\Enums\ShopRole;
use App\Filament\Pages\SupplierBalances;
use App\Models\{Purchase, User};
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class SupplierBalanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_supplier_ledger_filament_balances_and_controlled_corrections(): void
    {
        $owner=User::factory()->create(['role'=>ShopRole::Owner]);
        $staff=User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(UpdateShopSettings::class)->handle($owner,['currency'=>'USD','timezone'=>'UTC','till_label'=>'Test']);
        $product=app(SaveProduct::class)->handle($owner,['sku'=>'PAY','name'=>'Fixture','unit'=>'each','sale_price_minor'=>10,'low_stock_threshold'=>0,'is_active'=>true]);
        $record=app(RecordPurchase::class);
        $supplier=$record->addSupplier($owner,'Fixture supplier');
        $input=['supplier_id'=>$supplier->id,'reference'=>'Invoice 100','local_time'=>'2026-12-09 08:30','submission_id'=>(string) Str::uuid(),
            'lines'=>[['product_id'=>$product->id,'quantity'=>10,'unit_cost_minor'=>10]]];
        $purchase=$record->handle($owner,$input);
        $till=app(PostTillEntry::class)->handle($staff,['kind'=>'opening','amount_minor'=>100,'local_time'=>'2026-12-09 08:00','submission_id'=>(string) Str::uuid()]);
        $base=['purchase_id'=>$purchase->id,'local_time'=>'2026-12-09 09:00','description'=>'Paid 40','operation'=>'pay'];
        Livewire::test(SupplierBalances::class)->fillForm($base+['payment_source'=>'external','amount_minor'=>40])
            ->call('save')->assertHasNoErrors();
        $pay=app(ManageSupplierBalance::class);
        $second=array_replace($base,['payment_source'=>'till','amount_minor'=>30,'description'=>'Paid 30',
            'local_time'=>'2026-12-09 09:15','submission_id'=>(string) Str::uuid()]);
        $entry=$pay->handle($owner,$second);
        $this->assertSame($entry->id,$pay->handle($owner,$second)->id);
        $this->assertSame(30,$purchase->outstandingMinor());
        $this->assertSame(70,$till->expectedMinor());
        $this->assertDatabaseCount('cash_movements',1);
        $this->assertDatabaseCount('inventory_movements',0);
        $this->assertDatabaseCount('operating_expenses',0);
        $this->get('/admin')->assertOk()->assertSee('Unpaid supplier balances: 30');
        $this->get('/admin/supplier-balances?supplier='.$supplier->id.'&invoice='.$purchase->id)->assertOk()
            ->assertSee('Outstanding: 30')->assertSee('Paid 40')->assertSee('Paid 30');
        $this->actingAs($staff)->get('/admin/supplier-balances')->assertForbidden();
        $this->actingAs($owner);
        $void=array_replace($base,['operation'=>'void','description'=>'Correct the document','local_time'=>'2026-12-09 10:20','submission_id'=>(string) Str::uuid()]);
        foreach ([$void, array_replace($second,['submission_id'=>(string) Str::uuid(),'amount_minor'=>31])] as $invalid) {
            try {
                $pay->handle($owner,$invalid);
                $this->fail('Invalid supplier operation was accepted.');
            } catch (ValidationException) {
                $this->assertSame(30,$purchase->outstandingMinor());
            }
        }
        $reverse=array_replace($base,['operation'=>'reverse','payment_id'=>$entry->id,'description'=>'Correct the till entry','local_time'=>'2026-12-09 10:00']);
        Livewire::test(SupplierBalances::class)->fillForm($reverse)->call('save')->assertHasNoErrors();
        $this->assertSame(100,$till->expectedMinor());
        $this->assertSame(60,$purchase->outstandingMinor());
        $pay->handle($owner,array_replace($reverse,['payment_id'=>$purchase->payments()->where('payment_source','external')->firstOrFail()->id,
            'local_time'=>'2026-12-09 10:15','submission_id'=>(string) Str::uuid()]));
        $pay->handle($owner,$void);
        $this->assertSame(0,$purchase->outstandingMinor());
        $replacement=$record->handle($owner,array_replace($input,['reference'=>'Replacement 100','replaces_purchase_id'=>$purchase->id,
            'local_time'=>'2026-12-09 11:00','submission_id'=>(string) Str::uuid()]));
        $this->assertSame($purchase->id,$replacement->replaces_purchase_id);
        $this->assertSame(100,$purchase->fresh()->total_minor);
        $this->assertDatabaseCount('purchases',2);
        $this->assertDatabaseCount('cash_movements',2);
        $this->assertDatabaseCount('inventory_movements',0);
        $this->assertDatabaseCount('operating_expenses',0);
    }
}
