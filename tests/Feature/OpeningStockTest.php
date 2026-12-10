<?php

namespace Tests\Feature;

use App\Actions\PostOpeningStock;
use App\Actions\UpdateShopSettings;
use App\Enums\ShopRole;
use App\Filament\Pages\OpeningStock;
use App\Models\AuditEvent;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class OpeningStockTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $owner = User::factory()->create(['role' => ShopRole::Owner]);
        app(UpdateShopSettings::class)->handle($owner, ['currency' => 'USD', 'timezone' => 'Africa/Harare', 'till_label' => 'Fixture']);
        $product = Product::create(['sku' => 'OPEN-1', 'name' => 'Opening fixture', 'unit' => 'box',
            'sale_price_minor' => 10, 'low_stock_threshold' => 0, 'is_active' => true]);
        $data = ['product_id' => $product->id, 'quantity' => 10, 'unit_cost_minor' => 4,
            'submission_id' => (string) Str::uuid(), 'local_time' => '2026-12-09 08:15'];

        return [$owner, $product, $data];
    }

    public function test_opening_posts_once_and_cannot_be_overwritten(): void
    {
        [$owner, $product, $data] = $this->fixture();
        $this->actingAs($owner)->get('/admin/opening-stock')->assertOk();

        $component = Livewire::test(OpeningStock::class);
        $data['submission_id'] = $component->get('submissionId');
        $component->fillForm(collect($data)->except('submission_id')->all())->call('save')->assertHasNoFormErrors();

        $entry = app(PostOpeningStock::class)->handle($owner, $data);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->assertDatabaseCount('opening_stock_entries', 1);
        $this->assertSame(1, AuditEvent::where('action', 'inventory.opened')->count());
        $this->assertEquals(10, $product->stockMovements()->sum('quantity_delta'));
        $this->assertSame(40, InventoryMovement::query()->sole()->value_delta_minor);
        $this->assertSame('2026-12-09 06:15:00', $entry->occurred_at);
        $this->get('/admin/products')->assertOk()->assertSee('Stock Balance');

        foreach ([['quantity' => 11], ['submission_id' => (string) Str::uuid()]] as $changes) {
            try {
                app(PostOpeningStock::class)->handle($owner, array_replace($data, $changes));
                $this->fail('Opening must not be repeated or changed.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('inventory_movements', 1);
            }
        }

        try {
            app(UpdateShopSettings::class)->handle($owner, ['currency' => 'EUR', 'timezone' => 'Africa/Harare', 'till_label' => 'Fixture']);
            $this->fail('Should not reinterpret posted currency.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('shop_settings', ['currency' => 'USD']);
        }
    }

    public function test_failed_audit_rolls_back_entry_and_movement(): void
    {
        [$owner, , $data] = $this->fixture();
        AuditEvent::creating(fn () => throw new \RuntimeException('Fixture audit failure'));
        try {
            app(PostOpeningStock::class)->handle($owner, $data);
            $this->fail('Expected error.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Fixture audit failure', $e->getMessage());
        }
        $this->assertDatabaseCount('opening_stock_entries', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_shopkeeper_does_not_open_stock(): void
    {
        $shopkeeper = User::factory()->create(['role' => ShopRole::Shopkeeper]);
        $this->actingAs($shopkeeper)->get('/admin/opening-stock')->assertForbidden();
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        app(PostOpeningStock::class)->handle($shopkeeper, []);
    }
}
