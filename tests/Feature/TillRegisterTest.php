<?php

namespace Tests\Feature;

use App\Actions\PostOpeningStock;
use App\Actions\PostSale;
use App\Actions\PostTillEntry;
use App\Actions\UpdateShopSettings;
use App\Enums\ShopRole;
use App\Filament\Pages\TillRegister;
use App\Models\AuditEvent;
use App\Models\CashMovement;
use App\Models\Product;
use App\Models\Sale;
use App\Models\TillDay;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class TillRegisterTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $owner = User::factory()->create(['role' => ShopRole::Owner]);
        app(UpdateShopSettings::class)->handle($owner, ['currency' => 'USD', 'timezone' => 'Africa/Harare', 'till_label' => 'Fixture']);
        $product = Product::create(['sku' => 'TILL-1', 'name' => 'Fixture', 'unit' => 'each',
            'sale_price_minor' => 10, 'low_stock_threshold' => 0, 'is_active' => true]);
        app(PostOpeningStock::class)->handle($owner, ['product_id' => $product->id, 'quantity' => 20, 'unit_cost_minor' => 4,
            'submission_id' => (string) Str::uuid(), 'local_time' => '2026-12-08 08:00']);
        $opening = ['kind' => 'opening', 'amount_minor' => 100, 'submission_id' => (string) Str::uuid(), 'local_time' => '2026-12-09 08:00'];
        $sale = ['payment_method' => 'cash', 'submission_id' => (string) Str::uuid(), 'local_time' => '2026-12-09 09:00',
            'lines' => [['product_id' => $product->id, 'quantity' => 8, 'unit_price_minor' => 10]]];

        return [$owner, $opening, $sale];
    }

    public function test_expected_till_cash_excludes_noncash_and_retries(): void
    {
        [$owner, $opening, $sale] = $this->fixture();
        $staff = User::factory()->create(['role' => ShopRole::Shopkeeper]);
        $this->actingAs($staff)->get('/admin/till-register')->assertOk();
        $panel = Livewire::test(TillRegister::class);
        $opening['submission_id'] = $panel->get('submissionId');
        $panel->fillForm(collect($opening)->except('submission_id')->all())->call('save')->assertHasNoFormErrors();
        $till = app(PostTillEntry::class)->handle($staff, $opening);
        $this->assertDatabaseCount('till_days', 1);
        $this->assertDatabaseCount('cash_movements', 0);

        $posted = app(PostSale::class)->handle($staff, $sale);
        $this->assertSame($posted->id, app(PostSale::class)->handle($staff, $sale)->id);
        $mobile = array_replace($sale, ['submission_id' => (string) Str::uuid(), 'payment_method' => 'mobile_money']);
        $mobile['lines'][0]['quantity'] = 6;
        app(PostSale::class)->handle($staff, $mobile);
        $deposit = ['kind' => 'deposit', 'amount_minor' => 50, 'description' => 'Banked change',
            'submission_id' => (string) Str::uuid(), 'local_time' => '2026-12-09 10:00'];
        $movement = app(PostTillEntry::class)->handle($staff, $deposit);
        $this->assertSame($movement->id, app(PostTillEntry::class)->handle($staff, $deposit)->id);
        $this->assertEquals(140, Sale::sum('total_minor'));
        $this->assertSame(130, $till->expectedMinor());
        $this->assertDatabaseCount('cash_movements', 2);
        $this->assertDatabaseHas('cash_movements', ['source_type' => 'sale', 'source_id' => $posted->id, 'amount_delta_minor' => 80]);
    }

    public function test_cash_sale_without_open_till_is_rejected_and_cash_posting_rolls_back_with_sale(): void
    {
        [$owner, $opening, $sale] = $this->fixture();
        try {
            app(PostSale::class)->handle($owner, $sale);
            $this->fail('Sale without an opening count was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('sales', 0);
        }

        app(PostTillEntry::class)->handle($owner, $opening);
        AuditEvent::creating(fn () => throw new \RuntimeException('Fixture transaction failure'));
        try {
            app(PostSale::class)->handle($owner, $sale);
            $this->fail('Expected failure.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Fixture transaction failure', $e->getMessage());
        }
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertSame(100, TillDay::query()->sole()->expectedMinor());
    }
}
