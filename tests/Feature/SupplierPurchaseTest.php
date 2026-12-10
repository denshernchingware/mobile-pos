<?php
namespace Tests\Feature;

use App\Actions\{PostOpeningStock, PostStockReceipt, RecordPurchase, ReversePosting, SaveProduct, UpdateShopSettings};
use App\Enums\ShopRole;
use App\Filament\Pages\{ReceiveStock, SupplierPurchases};
use App\Models\{InventoryMovement, Purchase, User};
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class SupplierPurchaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_purchase_and_partial_receiving_through_filament(): void
    {
        $owner = User::factory()->create(['role'=>ShopRole::Owner]);
        $staff = User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(UpdateShopSettings::class)->handle($owner, ['currency'=>'USD','timezone'=>'UTC','till_label'=>'Test']);
        $product = app(SaveProduct::class)->handle($owner, ['sku'=>'TEST','name'=>'Fixture','unit'=>'each','sale_price_minor'=>10,'low_stock_threshold'=>0,'is_active'=>true]);
        app(PostOpeningStock::class)->handle($owner, ['product_id'=>$product->id,'local_time'=>'2026-12-09 08:00','submission_id'=>(string) Str::uuid(),'quantity'=>1,'unit_cost_minor'=>10]);
        $line = ['product_id'=>$product->id,'quantity'=>10,'unit_cost_minor'=>10];
        $form = Livewire::test(SupplierPurchases::class)->set('supplierName','Test supplier')->call('addSupplier')->assertHasNoErrors();
        $submission = $form->get('submissionId');
        $preview = $form->get('data.reference');
        $this->assertMatchesRegularExpression('/^PUR-[0-9A-F-]{36}$/', $preview);
        $form->assertSee($preview)->fillForm(['local_time'=>'2026-12-09 08:15','lines'=>[$line]])->call('save')->assertHasNoErrors();
        $purchase = Purchase::query()->sole();
        $this->assertSame($preview, $purchase->reference);
        $this->assertNotSame($preview, $form->get('data.reference'));
        $this->assertSame(100, $purchase->total_minor);
        $this->assertSame(0, $purchase->receivedQuantity($product->id));
        $this->assertSame(1, InventoryMovement::query()->count());
        $this->get('/admin/supplier-purchases')->assertOk()->assertSee('0 of 10 received');

        $this->actingAs($staff);
        $this->get('/admin/supplier-purchases')->assertForbidden();
        $receipt = ['purchase_id'=>$purchase->id,'reference'=>'D100','local_time'=>'2026-12-09 09:00',
            'lines'=>[array_replace($line,['quantity'=>6])]];
        $receiptForm = Livewire::test(ReceiveStock::class);
        $delivery = $receiptForm->get('data.supplier_reference');
        $this->assertMatchesRegularExpression('/^DLV-[0-9A-F-]{36}$/', $delivery);
        $receiptForm->assertSee('Supplier or delivery reference')->fillForm($receipt)->assertSet('data.supplier_reference', $delivery)->call('save')->assertHasNoErrors();
        $this->assertSame(6, $purchase->receivedQuantity($product->id));
        $this->assertEquals(7, InventoryMovement::query()->sum('quantity_delta'));
        $receipt['reference'] = 'D101';
        $receipt['submission_id'] = (string) Str::uuid();
        $receipt['local_time'] = '2026-12-09 09:30';
        try {
            app(PostStockReceipt::class)->handle($staff, $receipt);
            $this->fail('Receiving 6 against 4 remaining must fail.');
        } catch (ValidationException) {
            $this->assertSame(6, $purchase->receivedQuantity($product->id));
        }

        $first = \App\Models\StockReceipt::query()->sole();
        $this->assertSame($delivery, $first->supplier_reference);
        $reversal = app(ReversePosting::class)->handle($owner, [
            'original_type'=>'stock_receipt','original_id'=>$first->id,'submission_id'=>(string) Str::uuid(),
            'local_time'=>'2026-12-09 10:00','reason'=>'Correct delivered quantity',
            'replacement'=>['reference'=>'D100 amended','lines'=>[array_replace($line,['quantity'=>4])]],
        ]);
        $this->assertDatabaseHas('stock_receipts',['id'=>$reversal->replacement_id,'purchase_id'=>$purchase->id]);
        $this->assertSame(4, $purchase->receivedQuantity($product->id));
        $receipt['local_time'] = '2026-12-09 10:30';
        $receipt['submission_id'] = $receiptForm->get('submissionId');
        $receipt['supplier_reference'] = 'SUP-PAPER-101';
        $receiptForm->set('data.supplier_reference', $receipt['supplier_reference'])
            ->fillForm(collect($receipt)->except(['submission_id', 'supplier_reference'])->all())
            ->assertSet('data.supplier_reference', 'SUP-PAPER-101')->call('save')->assertHasNoErrors();
        $saved = \App\Models\StockReceipt::query()->where('submission_id', $receipt['submission_id'])->sole();
        $this->assertSame('SUP-PAPER-101', $saved->supplier_reference);
        $this->assertSame($saved->id, app(PostStockReceipt::class)->handle($staff,$receipt)->id);
        $this->assertSame(10, $purchase->receivedQuantity($product->id));
        $this->assertEquals(11, InventoryMovement::query()->sum('quantity_delta'));
        $this->assertDatabaseCount('cash_movements',0);

        $action = app(RecordPurchase::class);
        $input = ['supplier_id'=>$purchase->supplier_id, 'local_time'=>'2026-12-09 08:15', 'lines'=>[$line], 'submission_id'=>$submission];
        $this->assertSame($purchase->id, $action->handle($owner, $input)->id);
        $this->assertSame($purchase->id, $action->handle($owner, $input + ['reference'=>'   '])->id);
        $this->assertDatabaseCount('purchases', 1);
        $legacy = $action->handle($owner, array_replace($input, ['submission_id'=>(string) Str::uuid(), 'reference'=>'P100']));
        $this->actingAs($owner);
        $form->fillForm(['supplier_id'=>$purchase->supplier_id,'local_time'=>'2026-12-09 08:15','lines'=>[$line]]);
        $nextPreview = $form->get('data.reference');
        $form->set('data.reference', 'forged')->call('save')->assertHasNoErrors();
        $this->assertDatabaseHas('purchases', ['reference'=>$nextPreview]);
        $this->assertDatabaseMissing('purchases', ['reference'=>'forged']);
        $this->assertSame('P100', $legacy->refresh()->reference);
        $this->assertSame($preview, $purchase->refresh()->reference);
        $this->assertDatabaseCount('purchases', 3);
    }
}
