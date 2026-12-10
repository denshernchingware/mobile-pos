<?php

namespace Tests\Feature;

use App\Actions\{PostOpeningStock, PublishExchangeRate, SaveProduct, UpdateShopSettings};
use App\Enums\ShopRole;
use App\Filament\Pages\OpeningStock;
use App\Models\{InventoryMovement, OpeningStockEntry, User};
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class NativeOpeningStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_original_currency_and_extended_value_are_frozen_with_exact_replay(): void
    {
        config(['pos.multicurrency_enabled'=>true]);
        $owner = User::factory()->create(['role'=>ShopRole::Owner]);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(UpdateShopSettings::class)->handle($owner, ['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'Till']);
        $product = fn (string $sku) => app(SaveProduct::class)->handle($owner, [
            'sku'=>$sku,'name'=>'Fixture '.$sku,'unit'=>'each','sale_price_minor'=>100,'low_stock_threshold'=>0,'is_active'=>true,
        ]);
        $form = Livewire::test(OpeningStock::class)->assertSee('Original cost currency');
        $input = ['product_id'=>$product('A')->id,'quantity'=>3,'unit_cost_minor'=>1,'cost_currency'=>'ZWG',
            'local_time'=>'2026-12-09 08:00','submission_id'=>$form->get('submissionId')];
        $form->fillForm(collect($input)->except('submission_id')->all())->call('save')->assertHasErrors('data.cost_currency');
        $this->assertDatabaseCount('inventory_movements', 0);
        $rates = app(PublishExchangeRate::class);
        $rate = $rates->handle($owner, ['effective_date'=>'2026-12-09','quote_per_base'=>'3']);
        $form->call('save')->assertHasNoErrors();
        $posted = OpeningStockEntry::query()->sole();
        $this->assertSame(0, $posted->unit_cost_minor);
        $this->assertSame(1, $posted->native_unit_cost_minor);
        $this->assertSame(3, $posted->native_total_minor);
        $this->assertSame(1, $posted->base_total_minor);
        $this->assertSame($rate->id, $posted->exchange_rate_snapshot['exchange_rate_id']);
        $this->assertSame(1, InventoryMovement::query()->sole()->value_delta_minor);
        $rates->handle($owner, ['effective_date'=>'2026-12-09','quote_per_base'=>'10','reason'=>'Updated quote']);
        $action = app(PostOpeningStock::class);
        foreach ([['U', 3, null, null, null], ['Q', 0, null, null, 0], ['Z', 3, 0, 'ZWG', 0]] as [$sku,$qty,$cost,$currency,$value]) {
            $entry = $action->handle($owner, array_replace($input, ['product_id'=>$product($sku)->id,'submission_id'=>(string) Str::uuid(),
                'quantity'=>$qty,'unit_cost_minor'=>$cost,'cost_currency'=>$currency]));
            $this->assertSame($currency, $entry->cost_currency);
            $this->assertSame($value, InventoryMovement::query()->where('source_id',$entry->id)->sole()->value_delta_minor);
        }
        config(['pos.multicurrency_enabled'=>false]);
        $this->assertSame($posted->id, $action->handle($owner, $input)->id);
        $this->assertSame('3', $posted->refresh()->exchange_rate_snapshot['quote_per_base']);
        $this->assertSame(1, InventoryMovement::query()->where('source_id',$posted->id)->sole()->value_delta_minor);
        foreach ([['product_id', ['unit_cost_minor'=>2]], ['cost_currency', ['product_id'=>$product('B')->id,'submission_id'=>(string) Str::uuid()]]] as [$field,$changes]) {
            try {
                $action->handle($owner, array_replace($input, $changes));
                $this->fail('Expected validation: '.$field);
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }
        $this->assertDatabaseCount('opening_stock_entries', 4);
        $this->assertDatabaseCount('inventory_movements', 4);
        $this->actingAs(User::factory()->create(['role'=>ShopRole::Shopkeeper]))->get('/admin/opening-stock')->assertForbidden();
    }
}
