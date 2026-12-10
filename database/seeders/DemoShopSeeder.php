<?php
namespace Database\Seeders;

use App\Actions\{ManageSupplierBalance, PostOpeningStock, PostOperatingExpense, PostSale, PostStockCount, PostStockReceipt, PostTillClose, PostTillEntry, RecordPurchase, SaveProduct, UpdateShopSettings};
use App\Enums\ShopRole;
use App\Models\{Product, ShopSetting, User};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DemoShopSeeder
{
    public function seed(User $owner): array
    {
        $connection = DB::connection();
        $path = $connection->getDatabaseName();
        $isolated = $connection->getDriverName() === 'sqlite' && (
            (app()->environment('testing') && $path === ':memory:') ||
            (app()->environment('local') && realpath($path) !== false && realpath($path) === realpath(database_path('database.sqlite')))
        );
        if (!$isolated || !$owner->isOwner() || Product::query()->exists()) {
            throw new \LogicException('Demo seeding requires the verified empty local SQLite or an isolated testing database.');
        }

        return DB::transaction(function () use ($owner) {
            $staff = User::factory()->create(['name'=>'Tari Demo Shopkeeper', 'email'=>'tari-shopkeeper@example.test',
                'role'=>ShopRole::Shopkeeper, 'is_active'=>true, 'password'=>Str::random(48)]);
            $settings=ShopSetting::query()->findOrFail(ShopSetting::ID);
            $zone = $settings->timezone ?? 'Africa/Harare';
            $first = CarbonImmutable::now($zone)->subDays(2)->toDateString();
            $second = CarbonImmutable::now($zone)->subDay()->toDateString();
            if (!$settings->currency || !$settings->timezone || !$settings->till_label) {
                app(UpdateShopSettings::class)->handle($owner, ['currency'=>$settings->currency ?? 'USD', 'timezone'=>$zone,
                    'till_label'=>$settings->till_label ?? 'Demo: Hillside Corner Shop']);
            }
            $products = [];
            foreach ([
                'RICE' => ['White rice 2 kg', 475, 320, 18, 5],
                'OIL' => ['Cooking oil 1 L', 310, 210, 12, 4],
                'SOAP' => ['Laundry soap bar', 135, 78, 8, 7],
            ] as $sku => [$name, $price, $cost, $stock, $low]) {
                $product = app(SaveProduct::class)->handle($owner, ['sku'=>$sku, 'name'=>$name, 'unit'=>'each',
                    'sale_price_minor'=>$price, 'low_stock_threshold'=>$low, 'is_active'=>true]);
                $products[$sku] = [$product, $price];
                $this->post(PostOpeningStock::class, $owner, "$first 07:10", ['product_id'=>$product->id,'quantity'=>$stock,'unit_cost_minor'=>$cost]);
            }
            $orders = app(RecordPurchase::class);
            $food = $orders->addSupplier($owner, 'Demo: Mavambo Food Wholesalers');
            $home = $orders->addSupplier($owner, 'Demo: Sunrise Household Supplies');
            $line = fn ($sku,$qty,$cost)=>['product_id'=>$products[$sku][0]->id,'quantity'=>$qty,'unit_cost_minor'=>$cost];
            $purchase1 = $this->post(RecordPurchase::class,$owner,"$first 07:20",['supplier_id'=>$food->id,'reference'=>'DEMO-FOOD-101',
                'lines'=>[$line('RICE',12,330),$line('OIL',10,220)]]);
            $purchase2 = $this->post(RecordPurchase::class,$owner,"$first 07:25",['supplier_id'=>$home->id,'reference'=>'DEMO-HOME-202',
                'lines'=>[$line('SOAP',6,80)]]);
            $this->post(PostTillEntry::class,$staff,"$first 07:30",['kind'=>'opening','amount_minor'=>4000]);
            $this->post(PostStockReceipt::class,$staff,"$first 08:00",['purchase_id'=>$purchase1->id,'reference'=>'DEMO-DELIVERY-01',
                'lines'=>[$line('RICE',8,330),$line('OIL',10,220)]]);
            $this->post(PostStockReceipt::class,$staff,"$first 08:15",['purchase_id'=>$purchase2->id,'reference'=>'DEMO-DELIVERY-02',
                'lines'=>[$line('SOAP',6,80)]]);
            $saleLine=fn ($sku,$qty)=>['product_id'=>$products[$sku][0]->id,'quantity'=>$qty,'unit_price_minor'=>$products[$sku][1]];
            $saleIds=[];
            foreach ([
                ['09:00','cash',[$saleLine('RICE',2),$saleLine('SOAP',1)]],
                ['10:05','mobile_money',[$saleLine('OIL',3)]],
                ['11:15','card',[$saleLine('SOAP',5)]],
            ] as [$time,$method,$lines]) {
                $saleIds[]=$this->post(PostSale::class,$staff,"$first $time",['payment_method'=>$method,'lines'=>$lines])->id;
            }
            $this->post(PostOperatingExpense::class,$staff,"$first 12:00",['category'=>'transport','payment_source'=>'till','amount_minor'=>350,'description'=>'Delivery transport']);
            $this->post(PostOperatingExpense::class,$staff,"$first 12:30",['category'=>'electricity','payment_source'=>'external','amount_minor'=>575,'description'=>'Electricity top-up']);
            $this->post(ManageSupplierBalance::class,$owner,"$first 13:00",['operation'=>'pay','purchase_id'=>$purchase1->id,
                'amount_minor'=>1200,'payment_source'=>'external','description'=>'First supplier instalment']);
            $this->post(PostTillEntry::class,$staff,"$first 15:00",['kind'=>'deposit','amount_minor'=>1000,'description'=>'Bank deposit']);
            $this->post(PostStockCount::class,$staff,"$first 16:00",['product_id'=>$products['SOAP'][0]->id,'counted_quantity'=>7]);
            // Open 4000 + cash sales 1085 - transport 350 - deposit 1000 = 3735.
            $this->post(PostTillClose::class,$staff,"$first 17:00",['counted_amount_minor'=>3710]);

            $this->post(PostTillEntry::class,$staff,"$second 07:30",['kind'=>'opening','amount_minor'=>3710]);
            $this->post(PostStockReceipt::class,$staff,"$second 08:20",['purchase_id'=>$purchase1->id,'reference'=>'DEMO-DELIVERY-03','lines'=>[$line('RICE',4,330)]]);
            foreach ([
                ['09:05','mobile_money',[$saleLine('RICE',3)]],
                ['10:25','cash',[$saleLine('OIL',2),$saleLine('SOAP',3)]],
                ['11:10','cash',[$saleLine('SOAP',2)]],
            ] as [$time,$method,$lines]) {
                $saleIds[]=$this->post(PostSale::class,$staff,"$second $time",['payment_method'=>$method,'lines'=>$lines])->id;
            }
            $this->post(PostOperatingExpense::class,$staff,"$second 12:00",['category'=>'food','payment_source'=>'till','amount_minor'=>225,'description'=>'Shop lunch']);
            $this->post(ManageSupplierBalance::class,$owner,"$second 13:00",['operation'=>'pay','purchase_id'=>$purchase2->id,
                'amount_minor'=>480,'payment_source'=>'till','description'=>'Household invoice paid from till']);
            $this->post(PostStockCount::class,$staff,"$second 16:00",['product_id'=>$products['OIL'][0]->id,'counted_quantity'=>17]);
            // Open 3710 + cash sales 1295 - lunch 225 - supplier payment 480 = 4300.
            $this->post(PostTillClose::class,$staff,"$second 17:00",['counted_amount_minor'=>4300]);
            return ['from'=>$first,'to'=>$second,'sales'=>$saleIds,'transaction_count'=>26];
        },3);
    }

    private function post(string $action, User $actor, string $time, array $input): mixed
    {
        return app($action)->handle($actor, $input + ['local_time'=>$time, 'submission_id'=>(string) Str::uuid()]);
    }
}
