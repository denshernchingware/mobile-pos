<?php
namespace Tests\Feature;

use App\Actions\{ManageSupplierBalance, PostOpeningStock, PostStockReceipt, PostTillEntry, PublishExchangeRate, RecordPurchase, ReversePosting, SaveProduct, UpdateShopSettings};
use App\Enums\ShopRole;
use App\Filament\Pages\{SupplierBalances, SupplierPurchases, ReceiveStock};
use App\Models\{CashMovement, InventoryMovement, Purchase, SupplierPaymentEntry, User};
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class NativeSupplierTest extends TestCase
{
    use RefreshDatabase;

    public function test_usd_invoice_split_physical_and_ecocash_payments(): void
    {
        [$owner, $supplier, $product] = $this->fixtures('100');
        $form = Livewire::test(SupplierPurchases::class);
        $form->fillForm(['supplier_id'=>$supplier->id, 'local_time'=>'2026-12-09 08:10', 'invoice_currency'=>'USD',
            'lines'=>[['product_id'=>$product->id,'quantity'=>1,'unit_cost_minor'=>2000]]])->call('save')->assertHasNoErrors();
        $invoice = Purchase::query()->sole();
        $this->assertSame(2000, $invoice->invoiceTotalMinor());
        app(PostTillEntry::class)->handle($owner, ['kind'=>'opening','local_time'=>'2026-12-09 08:00','amount_minor'=>1000,'submission_id'=>(string) Str::uuid()]);
        $paymentForm = Livewire::test(SupplierBalances::class);
        $pay = ['operation'=>'pay','purchase_id'=>$invoice->id,'local_time'=>'2026-12-09 09:00','description'=>'Cash voucher',
            'amount_minor'=>500,'payment_source'=>'till','payment_currency'=>'USD','payment_channel'=>'cash'];
        $paymentForm->fillForm($pay + ['invoice_credit_minor'=>550,'credit_reason'=>'Attempted extra same-currency credit'])
            ->call('save')->assertHasErrors('data.invoice_credit_minor');
        $paymentForm->fillForm(['invoice_credit_minor'=>null,'credit_reason'=>null])->call('save')->assertHasNoErrors();
        $eco = array_replace($pay, ['amount_minor'=>20000,'payment_source'=>'external','payment_currency'=>'ZWG','payment_channel'=>'ecocash','description'=>'ECO receipt 567']);
        $eco['submission_id'] = $paymentForm->get('submissionId');
        $paymentForm->fillForm(collect($eco)->except('submission_id')->all())->call('save')->assertHasNoErrors();

        $this->assertSame(1300, $invoice->outstandingMinor());
        $this->assertSame(-500, CashMovement::query()->sole()->amount_delta_minor);
        $saved = SupplierPaymentEntry::query()->where('payment_channel','ecocash')->sole();
        $this->assertSame(20000, $saved->native_amount_delta_minor);
        $this->assertSame(200, $saved->base_amount_delta_minor);
        $this->assertSame(200, $saved->amount_delta_minor);
        $action = app(ManageSupplierBalance::class);
        $this->assertSame($saved->id, $action->handle($owner, $eco)->id);
        $paymentForm->fillForm(collect($eco)->except('submission_id')->all())->call('save')->assertHasErrors('data.description');
        $paymentForm->fillForm(['description'=>'ECO receipt 568','invoice_credit_minor'=>250])->call('save')->assertHasErrors('data.credit_reason');
        $paymentForm->fillForm(['credit_reason'=>'Supplier confirmed 250','invoice_credit_minor'=>1500])->call('save')->assertHasErrors('data.amount_minor');
        $paymentForm->fillForm(['invoice_credit_minor'=>250])->call('save')->assertHasNoErrors();
        $this->assertSame(1050, $invoice->outstandingMinor());
        $confirmed = SupplierPaymentEntry::query()->where('description','ECO receipt 568')->sole();
        $this->assertSame(200, $confirmed->suggested_invoice_credit_minor);
        $this->assertSame(250, $confirmed->amount_delta_minor);
        app(PublishExchangeRate::class)->handle($owner, ['effective_date'=>'2026-12-09','quote_per_base'=>'125','reason'=>'Updated quote']);
        $reversal = $action->handle($owner, ['operation'=>'reverse','purchase_id'=>$invoice->id,'payment_id'=>$saved->id,
            'local_time'=>'2026-12-09 09:10','description'=>'Reverse first EcoCash','submission_id'=>(string) Str::uuid()]);
        $this->assertSame(-20000, $reversal->native_amount_delta_minor);
        $this->assertSame(-200, $reversal->base_amount_delta_minor);
        $this->assertSame('100', $reversal->exchange_rate_snapshot['quote_per_base']);
        $this->assertSame(1250, $invoice->outstandingMinor());
        $this->assertDatabaseCount('cash_movements', 1);
        $this->get('/admin/supplier-balances?invoice='.$invoice->id)->assertOk()->assertSee('1250 outstanding (USD)')->assertSee('via EcoCash');
        $this->get('/admin')->assertOk()->assertSee('Unpaid supplier balances: 1250 (USD)');
    }

    public function test_linked_receipts_allocate_frozen_usd_cost_with_exact_final_value_and_reversal(): void
    {
        [$owner, $supplier, $product] = $this->fixtures('3');
        $invoice = app(RecordPurchase::class)->handle($owner, ['supplier_id'=>$supplier->id,'local_time'=>'2026-12-09 08:05',
            'invoice_currency'=>'ZWG','submission_id'=>(string) Str::uuid(),'lines'=>[['product_id'=>$product->id,'quantity'=>3,'unit_cost_minor'=>1]]]);
        $this->assertSame(3, $invoice->invoiceTotalMinor());
        $this->assertSame(1, $invoice->total_minor);
        app(PublishExchangeRate::class)->handle($owner, ['effective_date'=>'2026-12-09','quote_per_base'=>'100','reason'=>'Updated quote']);
        $input = ['purchase_id'=>$invoice->id,'reference'=>'D1','local_time'=>'2026-12-09 09:00',
            'lines'=>[['product_id'=>$product->id,'quantity'=>2,'unit_cost_minor'=>1]]];
        Livewire::test(ReceiveStock::class)->fillForm($input)->call('save')->assertHasNoErrors();
        $receipt = \App\Models\StockReceipt::query()->sole();
        $this->assertSame('3', $receipt->exchange_rate_snapshot['quote_per_base']);
        $this->assertSame(1, $invoice->receivedBaseMinor($product->id));
        $receiptAction = app(PostStockReceipt::class);
        $second = $receiptAction->handle($owner, array_replace($input, ['reference'=>'D2','submission_id'=>(string) Str::uuid(),
            'local_time'=>'2026-12-09 09:15','lines'=>[['product_id'=>$product->id,'quantity'=>1,'unit_cost_minor'=>1]]]));
        $this->assertSame(0, (int) $second->lines()->sole()->base_total_minor);
        app(ReversePosting::class)->handle($owner, ['original_type'=>'stock_receipt','original_id'=>$receipt->id,
            'local_time'=>'2026-12-09 09:30','reason'=>'Fix delivery reference','submission_id'=>(string) Str::uuid(),
            'replacement'=>['reference'=>'D1 revised','lines'=>$input['lines']]]);
        $this->assertSame(3, $invoice->receivedQuantity($product->id));
        $this->assertSame(1, $invoice->receivedBaseMinor($product->id));
        $this->assertSame(1, (int) InventoryMovement::query()->sum('value_delta_minor'));
        $this->assertDatabaseCount('cash_movements', 0);
    }

    private function fixtures(string $rate): array
    {
        config(['pos.multicurrency_enabled'=>true]);
        $owner = User::factory()->create(['role'=>ShopRole::Owner]);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(UpdateShopSettings::class)->handle($owner, ['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'Till']);
        app(PublishExchangeRate::class)->handle($owner, ['effective_date'=>'2026-12-09','quote_per_base'=>$rate]);
        $supplier = app(RecordPurchase::class)->addSupplier($owner, 'Test Supplier');
        $product = app(SaveProduct::class)->handle($owner, ['sku'=>'NATIVE','name'=>'Test Product','unit'=>'each','sale_price_minor'=>100,'low_stock_threshold'=>0,'is_active'=>true]);
        app(PostOpeningStock::class)->handle($owner, ['product_id'=>$product->id,'local_time'=>'2026-12-09 08:00','quantity'=>0,'unit_cost_minor'=>0,'submission_id'=>(string) Str::uuid()]);

        return [$owner, $supplier, $product];
    }
}
