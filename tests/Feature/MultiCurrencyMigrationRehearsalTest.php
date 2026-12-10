<?php

namespace Tests\Feature;

use App\Models\{Purchase, TillDay};
use App\Reports\PostedFinancials;
use App\Support\InventoryValuation;
use Illuminate\Support\Facades\{Artisan, DB, Schema};
use Illuminate\Support\Str;
use Tests\TestCase;

class MultiCurrencyMigrationRehearsalTest extends TestCase
{
    public function test_additive_migrations_and_rollback_preserve_synthetic_legacy_business_history(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pos-migration-test-');
        $this->assertIsString($file);
        $previous = config('database.connections.sqlite.database');
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>$file,'database.connections.sqlite.url'=>null]);
        DB::purge('sqlite');
        try {
            $paths = glob(database_path('migrations/*.php'));
            $legacy = array_values(array_filter($paths, fn ($path) => !preg_match('/_00001[6-9]_|_000020_/', basename($path))));
            $command = ['--database'=>'sqlite','--force'=>true,'--realpath'=>true,'--path'=>$legacy];
            $this->assertSame(0, Artisan::call('migrate', $command));
            $this->assertFalse(Schema::hasColumn('sales','native_tender_minor'));
            $this->seedLegacyRows();
            $tables = ['opening_stock_entries','inventory_movements','sales','sale_lines','till_days','cash_movements','till_closes','purchases','supplier_payment_entries','operating_expenses'];
            $before = array_map(fn ($table) => (array) DB::table($table)->first(), array_combine($tables,$tables));

            $this->assertSame(0, Artisan::call('migrate', ['--database'=>'sqlite','--force'=>true]));
            foreach ($before as $table=>$row) {
                $this->assertSame($row, array_intersect_key((array) DB::table($table)->first(), $row), $table.' legacy values');
            }
            $this->assertNull(DB::table('sales')->value('tender_currency'));
            $this->assertNull(DB::table('purchases')->value('invoice_currency'));
            $this->assertNull(DB::table('till_closes')->value('counted_zwg_minor'));
            $this->assertSame(900, TillDay::query()->sole()->expectedMinor());
            $this->assertSame(1500, Purchase::query()->sole()->outstandingMinor());
            $this->assertSame(500, InventoryValuation::forProduct(1)['value_minor']);
            $this->assertSame('200', (string) PostedFinancials::netSales('2026-12-09','2026-12-09'));
            $this->assertSame('50', (string) PostedFinancials::netExpenses('2026-12-09','2026-12-09'));

            $this->assertSame(0, Artisan::call('migrate:rollback', ['--database'=>'sqlite','--force'=>true]));
            $this->assertFalse(Schema::hasTable('exchange_rates'));
            $this->assertFalse(Schema::hasColumn('sales','native_tender_minor'));
            foreach ($before as $table=>$row) {
                $this->assertSame($row, (array) DB::table($table)->first(), $table.' rolled back values');
            }
            $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
            $this->assertSame(0, Artisan::call('migrate', ['--database'=>'sqlite','--force'=>true]));
            $this->assertSame(900, TillDay::query()->sole()->expectedMinor());
        } finally {
            DB::purge('sqlite');
            config(['database.connections.sqlite.database'=>$previous]);
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    private function seedLegacyRows(): void
    {
        $common = ['business_date'=>'2026-12-09', 'occurred_at'=>'2026-12-09 08:00:00','recorded_at'=>'2026-12-09 08:30:00','actor_id'=>1];
        $posting = fn () => $common + ['submission_id'=>(string) Str::uuid(), 'request_hash'=>str_repeat('f',64)];
        DB::table('users')->insert(['id'=>1,'name'=>'Fixture','email'=>'legacy@fixture.test','password'=>'not-a-login-hash','role'=>'owner','is_active'=>1]);
        DB::table('shop_settings')->where('id',1)->update(['currency'=>'USD','timezone'=>'UTC','till_label'=>'Legacy fixture']);
        DB::table('products')->insert(['id'=>1,'name'=>'Fixture','sku'=>'FIX','unit'=>'each','sale_price_minor'=>200,'low_stock_threshold'=>0,'is_active'=>1]);
        DB::table('opening_stock_entries')->insert($common + ['id'=>1,'submission_id'=>(string) Str::uuid(),'product_id'=>1,'quantity'=>5,'unit_cost_minor'=>100]);
        DB::table('inventory_movements')->insert($common + ['product_id'=>1,'source_type'=>'opening_stock','source_id'=>1,'quantity_delta'=>5,'value_delta_minor'=>500]);
        DB::table('sales')->insert($posting() + ['id'=>1,'payment_method'=>'card','total_minor'=>200,'cost_minor'=>100,'receipt_label'=>'Legacy fixture']);
        DB::table('sale_lines')->insert(['sale_id'=>1,'product_id'=>1,'product_label'=>'Legacy fixture','quantity'=>1,'unit_price_minor'=>200,'total_minor'=>200,'cost_minor'=>100]);
        DB::table('till_days')->insert($common + ['id'=>1,'submission_id'=>(string) Str::uuid(),'opening_amount_minor'=>1000]);
        DB::table('cash_movements')->insert(array_diff_key($common,['business_date'=>true]) + ['till_day_id'=>1,'kind'=>'withdrawal','amount_delta_minor'=>-100]);
        DB::table('till_closes')->insert(array_diff_key($common,['business_date'=>true]) + ['till_day_id'=>1,'submission_id'=>(string) Str::uuid(),
            'counted_amount_minor'=>880,'expected_amount_minor'=>900,'variance_minor'=>-20]);
        DB::table('suppliers')->insert(['id'=>1,'name'=>'Legacy fixture','actor_id'=>1]);
        DB::table('purchases')->insert($posting() + ['id'=>1,'supplier_id'=>1,'reference'=>'LEGACY-20','total_minor'=>2000]);
        DB::table('supplier_payment_entries')->insert($posting() + ['purchase_id'=>1,'amount_delta_minor'=>500,'payment_source'=>'external','description'=>'Legacy partial']);
        DB::table('operating_expenses')->insert($posting() + ['category'=>'other','amount_minor'=>50,'description'=>'Legacy expense','payment_source'=>'external']);
    }
}
