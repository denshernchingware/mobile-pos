<?php

namespace Tests\Feature;

use App\Actions\SaveProduct;
use App\Enums\ShopRole;
use App\Filament\Resources\Products\Pages\ManageProducts;
use App\Models\Product;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ProductCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_creates_searches_and_archives_products_without_creating_stock(): void
    {
        $owner = User::factory()->create(['role' => ShopRole::Owner]);
        $this->actingAs($owner)->get('/admin/products')->assertOk();
        $data = ['sku' => 'tea-1', 'name' => 'Tea', 'unit' => 'box', 'sale_price_minor' => 250,
            'low_stock_threshold' => 4, 'is_active' => true];

        Livewire::test(ManageProducts::class)
            ->callAction('create', data: $data)->assertHasNoActionErrors();
        $product = Product::query()->sole();
        $this->assertSame('TEA-1', $product->sku);

        Livewire::test(ManageProducts::class)
            ->callAction('create', data: array_merge($data, ['sku' => 'Tea-1']))
            ->assertHasActionErrors(['sku']);
        Livewire::test(ManageProducts::class)
            ->callAction('create', data: array_merge($data, ['sku' => 'TEA-2', 'sale_price_minor' => -1]))
            ->assertHasActionErrors(['sale_price_minor']);

        Livewire::test(ManageProducts::class)->searchTable('TEA-1')->assertCanSeeTableRecords([$product]);
        Livewire::test(ManageProducts::class)->searchTable('missing')->assertCanNotSeeTableRecords([$product]);
        Livewire::test(ManageProducts::class)
            ->callAction(TestAction::make('edit')->table($product), data: array_merge($data, ['is_active' => false]))
            ->assertHasNoActionErrors();
        $this->assertFalse($product->fresh()->is_active);
        $this->assertDatabaseHas('audit_events', ['actor_id' => $owner->id, 'action' => 'products.archived']);
        $this->assertDatabaseCount('products', 1);

        app(SaveProduct::class)->handle($owner, array_merge($data, ['is_active' => false, 'stock_balance' => 200]), $product);
        $this->assertArrayNotHasKey('stock_balance', $product->fresh()->getAttributes());
        $this->assertFalse($owner->can('delete', $product));
    }

    public function test_shopkeeper_can_view_catalog_but_cannot_write_it(): void
    {
        $shopkeeper = User::factory()->create(['role' => ShopRole::Shopkeeper]);
        $this->actingAs($shopkeeper)->get('/admin/products')->assertOk();
        Livewire::test(ManageProducts::class)->assertActionHidden('create');
        $this->expectException(AuthorizationException::class);
        app(SaveProduct::class)->handle($shopkeeper, []);
    }
}
