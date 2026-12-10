<?php

namespace Tests\Feature;

use App\Actions\PostOpeningStock;
use App\Actions\PostSale;
use App\Actions\PostStockReceipt;
use App\Actions\SaveProduct;
use App\Actions\UpdateShopSettings;
use App\Enums\ShopRole;
use App\Filament\Pages\RecordSale;
use App\Models\AuditEvent;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Support\InventoryValuation;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class RecordSaleTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $owner = User::factory()->create(['role' => ShopRole::Owner]);
        app(UpdateShopSettings::class)->handle($owner, ['currency' => 'USD', 'timezone' => 'Africa/Harare', 'till_label' => 'Fixture']);
        $product = Product::create(['sku' => 'SELL-1', 'name' => 'Sale fixture', 'unit' => 'box',
            'sale_price_minor' => 10, 'low_stock_threshold' => 0, 'is_active' => true]);
        app(PostOpeningStock::class)->handle($owner, ['product_id' => $product->id, 'quantity' => 10, 'unit_cost_minor' => 4,
            'submission_id' => (string) Str::uuid(), 'local_time' => '2026-12-08 08:15']);
        $receipt = ['reference' => 'REC-1', 'submission_id' => (string) Str::uuid(), 'local_time' => '2026-12-09 08:15',
            'lines' => [['product_id' => $product->id, 'quantity' => 5, 'unit_cost_minor' => 7]]];
        app(PostStockReceipt::class)->handle($owner, $receipt);
        app(\App\Actions\PostTillEntry::class)->handle($owner, ['kind'=>'opening', 'amount_minor'=>0,
            'submission_id'=>(string) Str::uuid(), 'local_time'=>'2026-12-09 08:00']);
        $sale = ['payment_method' => 'cash', 'submission_id' => (string) Str::uuid(), 'local_time' => '2026-12-09 09:15',
            'lines' => [['product_id' => $product->id, 'quantity' => 2, 'unit_price_minor' => 10]]];

        return [$owner, $product, $sale, $receipt];
    }

    public function test_filament_sale_freezes_price_and_cost_and_retry_posts_once(): void
    {
        [$owner, $product, $data] = $this->fixture();
        $staff = User::factory()->create(['role' => ShopRole::Shopkeeper]);
        $this->actingAs($staff)->get('/admin/record-sale')->assertOk();
        $undo = Repeater::fake();
        try {
            $component = Livewire::test(RecordSale::class);
            $data['submission_id'] = $component->get('submissionId');
            $component->fillForm(collect($data)->except('submission_id')->all())->call('save')->assertHasNoFormErrors();
        } finally {
            $undo();
        }

        $sale = app(PostSale::class)->handle($staff, $data);
        $this->assertSame($staff->id, $sale->actor_id);
        $this->assertSame(20, $sale->total_minor);
        $this->assertSame(10, $sale->cost_minor);
        $this->assertSame(10, $sale->lines()->sole()->unit_price_minor);
        $this->assertEquals(13, InventoryValuation::forProduct($product->id)['quantity']);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('inventory_movements', 3);
        $this->assertSame(1, AuditEvent::where('action', 'sales.posted')->count());

        $product->update(['sale_price_minor' => 99]);
        $this->assertSame(20, $sale->fresh()->total_minor);
        $this->assertSame(10, $sale->fresh()->cost_minor);
    }

    public function test_oversell_preopening_and_backdated_operations_are_rejected(): void
    {
        [$owner, $product, $sale, $receipt] = $this->fixture();
        $oversell = $sale;
        $oversell['lines'][0]['quantity'] = 16;
        foreach ([$oversell, array_replace($sale, ['local_time' => '2026-12-09 08:00'])] as $invalid) {
            try {
                app(PostSale::class)->handle($owner, $invalid);
                $this->fail('Invalid sale accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('sales', 0);
            }
        }

        $last = $sale;
        $last['lines'][0]['quantity'] = 15;
        app(PostSale::class)->handle($owner, $last);
        $this->assertEquals(0, InventoryValuation::forProduct($product->id)['quantity']);
        foreach ([fn () => app(PostSale::class)->handle($owner, array_replace($sale, ['submission_id' => (string) Str::uuid()])),
            fn () => app(PostStockReceipt::class)->handle($owner, array_replace($receipt, ['submission_id' => (string) Str::uuid()]))] as $blocked) {
            try {
                $blocked();
                $this->fail('Conflicting/historical transaction accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('sales', 1);
                $this->assertDatabaseCount('stock_receipts', 1);
            }
        }
    }

    public function test_sale_transaction_rolls_back_on_audit_failure(): void
    {
        [$owner, $product, $data] = $this->fixture();
        AuditEvent::creating(fn () => throw new \RuntimeException('Fixture failure'));
        try {
            app(PostSale::class)->handle($owner, $data);
            $this->fail('Expected failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Fixture failure', $exception->getMessage());
        }
        $this->assertDatabaseCount('sales', 0);
        $this->assertEquals(15, InventoryValuation::forProduct($product->id)['quantity']);
    }

    public function test_two_writers_cannot_both_sell_last_unit(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'pos-race-');
        $worker = <<<'PHP'
<?php
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$kernel=$app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
if (getenv('POS_RACE_SETUP') === '1') {
    if ($kernel->call('migrate',['--no-interaction'=>true]) !== 0) { echo $kernel->output(); exit(3); }
    $u=App\Models\User::factory()->create(['role'=>App\Enums\ShopRole::Owner]);
    app(App\Actions\UpdateShopSettings::class)->handle($u,['currency'=>'USD','timezone'=>'UTC','till_label'=>'Race']);
    $p=App\Models\Product::create(['sku'=>'RACE','name'=>'Fixture','unit'=>'unit','sale_price_minor'=>1,'low_stock_threshold'=>0,'is_active'=>true]);
    app(App\Actions\PostOpeningStock::class)->handle($u,['product_id'=>$p->id,'submission_id'=>(string) Illuminate\Support\Str::uuid(),'quantity'=>1,'unit_cost_minor'=>1,'local_time'=>'2026-12-08 08:00']);
    app(App\Actions\PostTillEntry::class)->handle($u,['kind'=>'opening','amount_minor'=>0,'submission_id'=>(string) Illuminate\Support\Str::uuid(),'local_time'=>'2026-12-08 08:00']);
    exit(0);
}
App\Models\Sale::creating(fn () => usleep(500000));
try {
    app(App\Actions\PostSale::class)->handle(App\Models\User::firstOrFail(), [
        'submission_id'=>(string) Illuminate\Support\Str::uuid(),'payment_method'=>'cash',
        'local_time'=>'2026-12-08 09:00','lines'=>[['product_id'=>1,'quantity'=>1,'unit_price_minor'=>2]],
    ]);
    echo 'posted';
} catch (Illuminate\Validation\ValidationException $e) {
    echo str_contains($e->getMessage(),'Not enough') ? 'out-of-stock' : $e->getMessage();
}
PHP;
        $process = fn (bool $setup) => (new \Symfony\Component\Process\Process([PHP_BINARY], base_path(), [
            'APP_ENV'=>'testing', 'DB_CONNECTION'=>'sqlite', 'DB_DATABASE'=>$path, 'DB_URL'=>false,
            'DB_TRANSACTION_MODE'=>'IMMEDIATE', 'POS_RACE_SETUP'=>$setup ? '1' : '0',
        ]))->setInput($worker);
        try {
            $process(true)->mustRun();
            $a=$process(false);
            $b=$process(false);
            $a->start();
            $b->start();
            $a->wait();
            $b->wait();
            $this->assertTrue($a->isSuccessful(), $a->getErrorOutput().$a->getOutput());
            $this->assertTrue($b->isSuccessful(), $b->getErrorOutput().$b->getOutput());
            $outcomes=[$a->getOutput(),$b->getOutput()];
            sort($outcomes);
            $this->assertSame(['out-of-stock','posted'],$outcomes);
            $pdo=new \PDO('sqlite:'.$path);
            $this->assertEquals(1,$pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn());
            $this->assertEquals(0,$pdo->query('SELECT SUM(quantity_delta) FROM inventory_movements')->fetchColumn());
            unset($pdo);
        } finally {
            foreach ([$path.'-wal',$path.'-shm',$path.'-journal',$path] as $file) {
                if (is_file($file)) { unlink($file); }
            }
        }
    }

}
