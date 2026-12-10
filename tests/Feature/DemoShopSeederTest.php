<?php
namespace Tests\Feature;

use App\Enums\ShopRole;
use App\Models\{Purchase, TillClose, User};
use Database\Seeders\DemoShopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoShopSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_fictional_fixture_has_26_consistent_transactions_and_cannot_duplicate(): void
    {
        $owner=User::factory()->create(['role'=>ShopRole::Owner,'email'=>'admin@pos.com']);
        $before=$owner->getRawOriginal('password');
        $payload=app(DemoShopSeeder::class)->seed($owner);
        $this->assertSame(26,$payload['transaction_count']);
        foreach (['opening_stock_entries'=>3,'purchases'=>2,'stock_receipts'=>3,'till_days'=>2,'sales'=>6,
            'operating_expenses'=>3,'supplier_payment_entries'=>2,'stock_counts'=>2,'till_closes'=>2] as $table=>$total) {
            $this->assertDatabaseCount($table,$total);
        }
        $this->assertDatabaseHas('cash_movements',['kind'=>'deposit','amount_delta_minor'=>-1000]);
        $this->assertSame([3735,4300],TillClose::query()->orderBy('business_date')->pluck('expected_amount_minor')->all());
        $this->assertSame([-25,0],TillClose::query()->orderBy('business_date')->pluck('variance_minor')->all());
        $this->assertSame([4960,0],Purchase::query()->orderBy('id')->get()->map->outstandingMinor()->all());
        $this->assertSame($before,$owner->fresh()->getRawOriginal('password'));
        $this->artisan('pos:seed-demo')->expectsOutput('Run this command only in the normal local database/database.sqlite.')->assertExitCode(1);
        $this->expectException(\LogicException::class);
        app(DemoShopSeeder::class)->seed($owner);
    }
}
