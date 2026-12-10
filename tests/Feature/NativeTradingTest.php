<?php

namespace Tests\Feature;

use App\Actions\{PostCashCorrection, PostOpeningStock, PostOperatingExpense, PostSale, PostTillEntry, PublishExchangeRate, ReversePosting, SaveProduct, UpdateShopSettings};
use App\Enums\{PostingCurrency, ShopRole};
use App\Filament\Pages\{RecordExpense, RecordSale};
use App\Models\{CashMovement, OperatingExpense, Sale, User};
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class NativeTradingTest extends TestCase
{
    use RefreshDatabase;

    public function test_sale_filament_records_base_revenue_and_native_cash_or_wallet_tender(): void
    {
        [$owner, $staff, $product, $till] = $this->fixtures();
        $this->actingAs($staff);
        $form = Livewire::test(RecordSale::class)->assertSee('Currency actually paid');
        $input = $this->at('08:30') + ['payment_method'=>'cash','tender_currency'=>'ZWG',
            'lines'=>[['product_id'=>$product->id,'quantity'=>3,'unit_price_minor'=>1]]];
        $input['submission_id'] = $form->get('submissionId');
        $form->fillForm(collect($input)->except('submission_id')->all())->call('save')->assertHasErrors('data.tender_currency');
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->rate($owner);
        $form->call('previewTender')->assertHasNoErrors()->assertSee('USD subtotal: 0.03 USD')->assertSee('ZiG due: 0.08 ZWG');
        $input['tender_quote_token'] = $form->get('tenderPreview')['token'];
        $input['confirmed_tender_minor'] = 8;
        $form->set('data.confirmed_tender_minor', 7)->call('save')->assertHasErrors('data.confirmed_tender_minor');
        $this->assertDatabaseCount('sales', 0);
        $form->set('data.confirmed_tender_minor', 8)->call('save')->assertHasNoErrors();
        $sale = Sale::query()->sole();
        $this->assertSame(3, $sale->total_minor);
        $this->assertSame(6, $sale->cost_minor);
        $this->assertSame(8, $sale->native_tender_minor);
        $this->assertSame(8, CashMovement::query()->sole()->native_amount_delta_minor);
        $this->assertSame(108, $till->expectedFor(PostingCurrency::ZWG));
        $this->assertSame(100, $till->expectedMinor());
        $this->assertSame($sale->id, app(PostSale::class)->handle($staff, $input)->id);
        $wallet = array_replace(collect($input)->except(['submission_id','tender_quote_token','confirmed_tender_minor'])->all(), ['payment_method'=>'ecocash','local_time'=>$this->at('08:40')['local_time']]);
        $form->fillForm($wallet)->call('previewTender')->assertHasNoErrors();
        $oldQuote = $form->get('tenderPreview')['token'];
        $this->rate($owner, '5');
        $form->set('data.confirmed_tender_minor', 8)->call('save')->assertHasErrors('data.tender_currency');
        $this->assertDatabaseCount('sales', 1);
        $this->assertNull($form->get('tenderPreview'));
        $form->call('previewTender')->assertSee('ZiG due: 0.15 ZWG')->assertSet('data.confirmed_tender_minor', null);
        $this->assertNotSame($oldQuote, $form->get('tenderPreview')['token']);
        $form->fillForm(['lines'=>[array_replace($wallet['lines'][0], ['quantity'=>4])]]);
        $form->call('save')->assertHasErrors('data.tender_currency');
        $this->assertDatabaseCount('sales', 1);
        $form->call('previewTender')->assertSee('ZiG due: 0.20 ZWG');
        $form->set('data.confirmed_tender_minor', 20)->call('save')->assertHasNoErrors();
        $this->assertSame('ecocash', Sale::query()->latest('id')->first()->payment_method->value);
        $this->assertDatabaseCount('cash_movements', 1);

        $this->assertSame(8, app(PostSale::class)->handle($staff, $input)->native_tender_minor);
        try {
            app(ReversePosting::class)->handle($owner, $this->at('08:50') + ['original_type'=>'sale','original_id'=>$sale->id,'reason'=>'Attempt repricing',
                'replacement'=>['lines'=>[array_replace($input['lines'][0], ['quantity'=>4])]]]);
            $this->fail('Unconfirmed ZiG repricing must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('replacement.tender_currency', $exception->errors());
        }
        $this->assertDatabaseCount('posting_reversals', 0);
        $reversal = app(ReversePosting::class)->handle($owner, $this->at('08:50') + ['original_type'=>'sale','original_id'=>$sale->id,'reason'=>'Correction',
            'replacement'=>['lines'=>$input['lines']]]);
        $undo = CashMovement::query()->where('kind','sale_reversal')->sole();
        $this->assertSame(-8, $undo->native_amount_delta_minor);
        $this->assertSame(-3, $undo->amount_delta_minor);
        $this->assertSame('2.5', $undo->exchange_rate_snapshot['quote_per_base']);
        $replacement = Sale::query()->findOrFail($reversal->replacement_id);
        $this->assertSame('cash', $replacement->payment_method->value);
        $this->assertSame('ZWG', $replacement->tender_currency);
        $this->assertSame(8, $replacement->native_tender_minor);
        $this->assertSame('2.5', $replacement->exchange_rate_snapshot['quote_per_base']);
        $this->assertSame(108, $till->expectedFor(PostingCurrency::ZWG));
        $this->assertSame(100, $till->expectedMinor());
        config(['pos.multicurrency_enabled'=>false]);
        $this->assertSame($sale->id, app(PostSale::class)->handle($staff, $input)->id);
        $this->assertDatabaseCount('sales', 3);
        $pdf = $this->get(route('pos.sales.receipt',$sale->id))->assertOk()->assertDownload($sale->reference.'.pdf')->getContent();
        foreach (['REVERSED', '8 ZWG', '2.5 ZWG', 'USD minor units'] as $phrase) {
            $this->assertStringContainsString(mb_convert_encoding($phrase, 'UTF-16BE', 'UTF-8'), $pdf);
        }
        $other = User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        $this->actingAs($other)->get(route('pos.sales.receipt',$sale->id))->assertNotFound();
    }

    public function test_expense_and_manual_cash_corrections_preserve_original_native_and_base(): void
    {
        [$owner, $staff, , $till] = $this->fixtures();
        $this->rate($owner);
        $this->actingAs($staff);
        $form = Livewire::test(RecordExpense::class);
        $input = $this->at('08:30') + ['category'=>'food','description'=>'Food','amount_minor'=>9,
            'payment_source'=>'till','payment_channel'=>'cash','payment_currency'=>'ZWG'];
        $input['submission_id'] = $form->get('submissionId');
        $form->fillForm(array_replace(collect($input)->except('submission_id')->all(), ['payment_channel'=>'onemoney']))
            ->call('save')->assertHasErrors('data.payment_channel');
        $form->fillForm(['payment_channel'=>'cash'])->call('save')->assertHasNoErrors();
        $expense = OperatingExpense::query()->sole();
        $this->assertSame(4, $expense->amount_minor);
        $this->assertSame(9, $expense->native_amount_minor);
        $this->assertSame(91, $till->expectedFor(PostingCurrency::ZWG));
        $this->assertSame($expense->id, app(PostOperatingExpense::class)->handle($staff, $input)->id);
        $form->fillForm(array_replace(collect($input)->except('submission_id')->all(), ['payment_channel'=>'onemoney','payment_source'=>'external']))
            ->call('save')->assertHasNoErrors();
        $this->assertDatabaseCount('cash_movements', 1);

        $manual = app(PostTillEntry::class)->handle($staff, $this->at('08:40') + ['kind'=>'addition','amount_minor'=>3,'currency'=>'ZWG','description'=>'Correction test']);
        $this->rate($owner, '5');
        $correction = app(PostCashCorrection::class)->handle($owner, $this->at('08:45') + [
            'original_movement_id'=>$manual->id,'correct_amount_minor'=>2,'reason'=>'Counted 2, not 3',
        ]);
        $undoManual = CashMovement::query()->where('kind','cash_correction')->sole();
        $this->assertSame(-1, $undoManual->native_amount_delta_minor);
        $this->assertSame(0, $correction->amount_delta_minor);
        $this->assertSame('2.5', $undoManual->exchange_rate_snapshot['quote_per_base']);
        $this->assertSame(93, $till->expectedFor(PostingCurrency::ZWG));
        $request = $this->at('08:50') + ['original_type'=>'operating_expense','original_id'=>$expense->id,'reason'=>'Reimbursed'];
        $undo = app(ReversePosting::class)->handle($owner, $request);
        $undoCash = CashMovement::query()->where('kind','operating_expense_reversal')->sole();
        $this->assertSame(9, $undoCash->native_amount_delta_minor);
        $this->assertSame(4, $undoCash->amount_delta_minor);
        $this->assertSame('2.5', $undoCash->exchange_rate_snapshot['quote_per_base']);
        $this->assertSame(102, $till->expectedFor(PostingCurrency::ZWG));
        $this->assertSame(100, $till->expectedMinor());
        config(['pos.multicurrency_enabled'=>false]);
        $this->assertSame($undo->id, app(ReversePosting::class)->handle($owner, $request)->id);
        $this->assertSame($expense->id, app(PostOperatingExpense::class)->handle($staff, $input)->id);
    }

    private function fixtures(): array
    {
        config(['pos.multicurrency_enabled'=>true]);
        $owner = User::factory()->create(['role'=>ShopRole::Owner]);
        $staff = User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(UpdateShopSettings::class)->handle($owner, ['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'Till']);
        $product = app(SaveProduct::class)->handle($owner, ['sku'=>'NATIVE','name'=>'Fixture product','unit'=>'each','sale_price_minor'=>1,'low_stock_threshold'=>0,'is_active'=>true]);
        app(PostOpeningStock::class)->handle($owner, $this->at('08:00') + ['product_id'=>$product->id,'quantity'=>20,'unit_cost_minor'=>2]);
        $till = app(PostTillEntry::class)->handle($staff, $this->at('08:00') + ['kind'=>'opening','amount_minor'=>100,'opening_zwg_minor'=>100]);

        return [$owner, $staff, $product, $till];
    }

    private function rate(User $owner, string $value = '2.5'): void
    {
        app(PublishExchangeRate::class)->handle($owner, ['effective_date'=>'2026-12-09','quote_per_base'=>$value,'reason'=>'Test rate']);
    }

    private function at(string $time): array
    {
        return ['local_time'=>'2026-12-09 '.$time,'submission_id'=>(string) Str::uuid()];
    }
}
