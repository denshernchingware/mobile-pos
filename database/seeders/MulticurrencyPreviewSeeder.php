<?php

namespace Database\Seeders;

use App\Actions\{PostOpeningStock, PostOperatingExpense, PostSale, PostTillClose, PostTillEntry, PublishExchangeRate, SaveProduct, UpdateShopSettings};
use App\Enums\ShopRole;
use App\Models\{Product, User};
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\{DB, Hash};
use Illuminate\Support\Str;
use LogicException;

final class MulticurrencyPreviewSeeder extends Seeder
{
    public function run(): void
    {
        $database = config('database.connections.sqlite.database');
        $directory = realpath(storage_path('app/private'));
        $path = is_string($database) ? realpath($database) : false;
        if (!app()->environment('multicurrency-preview') || config('database.default') !== 'sqlite' || !$path || !$directory
            || dirname($path) !== $directory || !preg_match('/^multicurrency-preview-[a-f0-9]{32}\.sqlite$/D', basename($path))
            || User::query()->exists() || Product::query()->exists()) {
            throw new LogicException('This fixture may be loaded only into a fresh disposable preview database.');
        }

        $ownerPassword = getenv('POS_PREVIEW_OWNER_PASSWORD');
        $staffPassword = getenv('POS_PREVIEW_STAFF_PASSWORD');
        if (!is_string($ownerPassword) || !is_string($staffPassword) || strlen($ownerPassword) < 20 || strlen($staffPassword) < 20 || $ownerPassword === $staffPassword) {
            throw new LogicException('Supply a generated preview password from the preview launcher.');
        }

        DB::transaction(function () use ($ownerPassword, $staffPassword): void {
            $owner = User::query()->create(['name'=>'Preview Owner','email'=>'owner@pos-preview.test','role'=>ShopRole::Owner,
                'password'=>Hash::make($ownerPassword), 'is_active'=>true]);
            $staff = User::query()->create(['name'=>'Preview Clerk','email'=>'clerk@pos-preview.test','role'=>ShopRole::Shopkeeper,
                'password'=>Hash::make($staffPassword), 'is_active'=>true]);
            app(UpdateShopSettings::class)->handle($owner, ['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'Hillside Preview Shop']);
            $product = app(SaveProduct::class)->handle($owner, ['sku'=>'PREVIEW-TEA','name'=>'Tea', 'unit'=>'each',
                'sale_price_minor'=>300,'low_stock_threshold'=>2,'is_active'=>true]);
            $first = now('Africa/Harare')->subDays(2)->toDateString();
            $second = now('Africa/Harare')->subDay()->toDateString();
            $at = fn (string $date, string $time) => ['local_time'=>$date.' '.$time, 'submission_id'=>(string) Str::uuid()];
            app(PublishExchangeRate::class)->handle($owner, ['effective_date'=>$first,'quote_per_base'=>'25']);
            app(PostOpeningStock::class)->handle($owner, $at($first,'08:00') + ['product_id'=>$product->id,'quantity'=>40,'unit_cost_minor'=>100]);
            $till = app(PostTillEntry::class);
            $sales = app(PostSale::class);
            $till->handle($staff, $at($first,'08:00') + ['kind'=>'opening','amount_minor'=>1000,'opening_zwg_minor'=>5000]);
            $cash = $at($first,'09:00') + ['tender_currency'=>'ZWG','payment_method'=>'cash','lines'=>[
                ['product_id'=>$product->id,'quantity'=>2,'unit_price_minor'=>300],
            ]];
            $quote = $sales->previewZwg($staff, $cash);
            $sales->handle($staff, $cash + ['tender_quote_token'=>$quote['token'],'confirmed_tender_minor'=>$quote['native_tender_minor']]);
            $sales->handle($owner, $at($first,'09:30') + ['tender_currency'=>'USD','payment_method'=>'card','lines'=>[
                ['product_id'=>$product->id,'quantity'=>1,'unit_price_minor'=>300],
            ]]);
            app(PostOperatingExpense::class)->handle($staff, $at($first,'10:00') + ['category'=>'transport','description'=>'Fictional transport',
                'amount_minor'=>5000,'payment_currency'=>'ZWG','payment_channel'=>'ecocash','payment_source'=>'external']);
            app(PostTillClose::class)->handle($staff, $at($first,'18:00') + ['counted_amount_minor'=>900,'counted_zwg_minor'=>22500]);
            $till->handle($staff, $at($second,'08:00') + ['kind'=>'opening','amount_minor'=>900,'opening_zwg_minor'=>22500]);
            app(PublishExchangeRate::class)->handle($owner, ['effective_date'=>$second,'quote_per_base'=>'26']);
            $wallet = $at($second,'09:00') + ['tender_currency'=>'ZWG','payment_method'=>'onemoney','lines'=>$cash['lines']];
            $quote = $sales->previewZwg($staff, $wallet);
            $sales->handle($staff, $wallet + ['tender_quote_token'=>$quote['token'],'confirmed_tender_minor'=>$quote['native_tender_minor']]);
        }, 3);
    }
}
