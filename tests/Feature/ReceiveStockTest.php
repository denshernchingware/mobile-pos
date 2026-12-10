<?php
namespace Tests\Feature;

use App\Actions\PostOpeningStock;
use App\Actions\PostStockReceipt;
use App\Actions\UpdateShopSettings;
use App\Enums\ShopRole;
use App\Filament\Pages\ReceiveStock;
use App\Models\Product;
use App\Models\User;
use App\Support\InventoryValuation;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ReceiveStockTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(?int $openingCost = 4): array
    {
        $owner = User::factory()->create(['role' => ShopRole::Owner]);
        app(UpdateShopSettings::class)->handle($owner, ['currency' => 'USD', 'timezone' => 'Africa/Harare', 'till_label' => 'Fixture']);
        $product = Product::create(['sku' => 'STOCK-1', 'name' => 'Stock fixture', 'unit' => 'box',
            'sale_price_minor' => 10, 'low_stock_threshold' => 0, 'is_active' => true]);
        app(PostOpeningStock::class)->handle($owner, ['product_id' => $product->id, 'quantity' => 10, 'unit_cost_minor' => $openingCost,
            'submission_id' => (string) Str::uuid(), 'local_time' => '2026-12-08 08:15']);
        $data = ['reference' => 'REC-1', 'supplier_reference' => 'Fixture supplier',
            'submission_id' => (string) Str::uuid(), 'local_time' => '2026-12-09 08:15',
            'lines' => [['product_id' => $product->id, 'quantity' => 5, 'unit_cost_minor' => 7]]];

        return [$owner, $product, $data];
    }

    public function test_shopkeeper_receives_stock_in_filament_and_retry_does_not_duplicate(): void
    {
        [$owner, $product, $data] = $this->fixture();
        $staff = User::factory()->create(['role' => ShopRole::Shopkeeper]);
        $this->actingAs($staff)->get('/admin/receive-stock')->assertOk();
        $undoFake = Repeater::fake();
        try {
            $component = Livewire::test(ReceiveStock::class);
            $data['submission_id'] = $component->get('submissionId');
            $component->fillForm(collect($data)->except('submission_id')->all())->call('save')->assertHasNoFormErrors();
        } finally {
            $undoFake();
        }

        $receipt = app(PostStockReceipt::class)->handle($staff, $data);
        $this->assertDatabaseCount('stock_receipts', 1);
        $this->assertDatabaseCount('stock_receipt_lines', 1);
        $this->assertDatabaseCount('inventory_movements', 2);
        $this->assertDatabaseHas('inventory_movements', [
            'source_type' => 'stock_receipt', 'source_id' => $receipt->id, 'actor_id' => $staff->id,
        ]);
        $this->assertSame(['quantity' => 15, 'value_minor' => 75, 'average_minor' => 5], InventoryValuation::forProduct($product->id));

        try {
            app(PostStockReceipt::class)->handle($staff, array_replace($data, ['reference' => 'CHANGED']));
            $this->fail('Mismatched replay was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('stock_receipts', 1);
        }
    }

    public function test_invalid_item_rejects_whole_receipt_and_missing_opening_cost_stays_unknown(): void
    {
        [$owner, $product, $data] = $this->fixture(openingCost: null);
        $other = Product::create(['sku' => 'STOCK-2', 'name' => 'Unopened', 'unit' => 'box',
            'sale_price_minor' => 10, 'low_stock_threshold' => 0, 'is_active' => true]);
        $invalid = $data;
        $invalid['lines'][] = ['product_id' => $other->id, 'quantity' => 1, 'unit_cost_minor' => 8];
        try {
            app(PostStockReceipt::class)->handle($owner, $invalid);
            $this->fail('Unopened item accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('stock_receipts', 0);
            $this->assertDatabaseCount('inventory_movements', 1);
        }
        app(PostStockReceipt::class)->handle($owner, $data);
        $this->assertSame(['quantity' => 15, 'value_minor' => null, 'average_minor' => null], InventoryValuation::forProduct($product->id));
    }
}
