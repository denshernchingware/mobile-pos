<?php

namespace Tests\Feature;

use App\Actions\PostOpeningStock;
use App\Actions\PostOperatingExpense;
use App\Actions\PostSale;
use App\Actions\PostStockReceipt;
use App\Actions\PostTillEntry;
use App\Actions\ReversePosting;
use App\Actions\UpdateShopSettings;
use App\Enums\ShopRole;
use App\Filament\Pages\CorrectPosting;
use App\Models\OperatingExpense;
use App\Models\PostingReversal;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class CorrectPostingTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $owner=User::factory()->create(['role'=>ShopRole::Owner]);
        $staff=User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        app(UpdateShopSettings::class)->handle($owner,['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'Fixture']);
        $till=app(PostTillEntry::class)->handle($staff,['kind'=>'opening','amount_minor'=>100,'local_time'=>'2026-12-09 08:00','submission_id'=>(string)Str::uuid()]);
        $product=Product::create(['sku'=>'REV','name'=>'Fixture','unit'=>'each','sale_price_minor'=>10,'low_stock_threshold'=>0,'is_active'=>true]);
        app(PostOpeningStock::class)->handle($owner,['product_id'=>$product->id,'quantity'=>10,'unit_cost_minor'=>4,
            'local_time'=>'2026-12-09 08:00','submission_id'=>(string)Str::uuid()]);
        return [$owner,$staff,$till,$product];
    }

    public function test_cash_sale_reversal_restores_stock_and_till_once_and_failed_replacement_is_atomic(): void
    {
        [$owner,$staff,$till,$product]=$this->fixture();
        $sale=app(PostSale::class)->handle($staff,['payment_method'=>'cash','local_time'=>'2026-12-09 09:00','submission_id'=>(string)Str::uuid(),
            'lines'=>[['product_id'=>$product->id,'quantity'=>2,'unit_price_minor'=>10]]]);
        $data=['original_type'=>'sale','original_id'=>$sale->id,'reason'=>'Duplicated sale','local_time'=>'2026-12-09 10:00','submission_id'=>(string)Str::uuid()];
        try {
            app(ReversePosting::class)->handle($owner,$data+['replacement'=>['payment_method'=>'cash','lines'=>[
                ['product_id'=>$product->id,'quantity'=>11,'unit_price_minor'=>10],
            ]]]);
            $this->fail('Oversold replacement accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('replacement.lines',$e->errors());
            $this->assertDatabaseCount('posting_reversals',0);
            $this->assertSame(120,$till->expectedMinor());
            $this->assertEquals(8,$product->stockMovements()->sum('quantity_delta'));
        }

        app(ReversePosting::class)->handle($owner,$data);
        app(ReversePosting::class)->handle($owner,$data);
        $this->assertSame(20,$sale->fresh()->total_minor);
        $this->assertSame(8,$sale->fresh()->cost_minor);
        $this->assertSame(100,$till->expectedMinor());
        $this->assertEquals(10,$product->stockMovements()->sum('quantity_delta'));
        $this->assertDatabaseCount('posting_reversals',1);
        $this->assertDatabaseCount('cash_movements',2);
    }

    public function test_owner_filament_expense_replacement_retains_original_and_its_audit_link(): void
    {
        [$owner,$staff,$till]=$this->fixture();
        $expense=app(PostOperatingExpense::class)->handle($staff,['category'=>'food','payment_source'=>'till','amount_minor'=>20,
            'description'=>'Original','local_time'=>'2026-12-09 09:00','submission_id'=>(string)Str::uuid()]);
        $this->actingAs($staff)->get('/admin/correct-posting')->assertForbidden();
        $this->actingAs($owner)->get('/admin/correct-posting')->assertOk();
        Livewire::test(CorrectPosting::class)->fillForm([
            'original_type'=>'operating_expense','original_id'=>$expense->id,'reason'=>'Correct amount','local_time'=>'2026-12-09 10:00',
            'replace'=>true,'replacement'=>['category'=>'food','payment_source'=>'till','amount_minor'=>12,'description'=>'Corrected amount'],
        ])->call('save')->assertHasNoFormErrors();
        $reversal=PostingReversal::query()->sole();
        $this->assertEquals($expense->id,$reversal->original_id);
        $this->assertSame(20,$expense->fresh()->amount_minor);
        $this->assertSame(12,OperatingExpense::findOrFail($reversal->replacement_id)->amount_minor);
        $this->assertSame(88,$till->expectedMinor());
        $this->assertDatabaseHas('audit_events',['subject_type'=>'posting_reversal','subject_id'=>$reversal->id,'reason'=>'Correct amount']);
    }

    public function test_receipt_reversal_can_link_replacement_but_cannot_undo_used_stock(): void
    {
        [$owner,$staff,,$p]=$this->fixture();
        $input=['reference'=>'Original receipt','local_time'=>'2026-12-09 09:00','submission_id'=>(string)Str::uuid(),
            'lines'=>[['product_id'=>$p->id,'quantity'=>3,'unit_cost_minor'=>5]]];
        $receipt=app(PostStockReceipt::class)->handle($staff,$input);
        $data=['original_type'=>'stock_receipt','original_id'=>$receipt->id,'reason'=>'Received two','local_time'=>'2026-12-09 10:00',
            'submission_id'=>(string)Str::uuid(),'replacement'=>['reference'=>'Corrected receipt','lines'=>[
                ['product_id'=>$p->id,'quantity'=>2,'unit_cost_minor'=>5],
            ]]];
        $r=app(ReversePosting::class)->handle($owner,$data);
        $this->assertSame(3,$receipt->lines()->sole()->quantity);
        $this->assertEquals(12,$p->stockMovements()->sum('quantity_delta'));
        app(PostSale::class)->handle($staff,['payment_method'=>'card','local_time'=>'2026-12-09 11:00','submission_id'=>(string)Str::uuid(),
            'lines'=>[['product_id'=>$p->id,'quantity'=>1,'unit_price_minor'=>10]]]);
        $this->expectException(ValidationException::class);
        app(ReversePosting::class)->handle($owner,array_replace($data,['original_id'=>$r->replacement_id,'local_time'=>'2026-12-09 12:00',
            'submission_id'=>(string)Str::uuid(),'replacement'=>null]));
    }

    public function test_owner_can_replace_a_sale_using_filament_item_inputs(): void
    {
        [$owner,$staff,$till,$p]=$this->fixture();
        $sale=app(PostSale::class)->handle($staff,['payment_method'=>'cash','local_time'=>'2026-12-09 09:00','submission_id'=>(string)Str::uuid(),
            'lines'=>[['product_id'=>$p->id,'quantity'=>2,'unit_price_minor'=>10]]]);
        $this->actingAs($owner);
        $undo=\Filament\Forms\Components\Repeater::fake();
        try {
            Livewire::test(CorrectPosting::class)->fillForm([
                'original_type'=>'sale','original_id'=>$sale->id,'reason'=>'Correct sale quantity','local_time'=>'2026-12-09 10:00',
                'replace'=>true,'replacement'=>['payment_method'=>'cash','lines'=>[
                    ['product_id'=>$p->id,'quantity'=>1,'unit_price_minor'=>12],
                ]],
            ])->call('save')->assertHasNoFormErrors();
        } finally {
            $undo();
        }
        $reversal=PostingReversal::query()->sole();
        $this->assertSame(12, Sale::findOrFail($reversal->replacement_id)->total_minor);
        $this->assertSame(112,$till->expectedMinor());
        $this->assertEquals(9,$p->stockMovements()->sum('quantity_delta'));
    }

}
