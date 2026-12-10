<?php

namespace Tests\Feature;

use App\Actions\{PostOpeningStock, PostSale, PostTillClose, PostTillEntry, PublishExchangeRate, ReversePosting, SaveProduct, UpdateShopSettings};
use App\Enums\ShopRole;
use App\Filament\Pages\Dashboard;
use App\Models\User;
use App\Reports\{CashAudit, CurrencyActivity};
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class MultiCurrencyReportingTest extends TestCase
{
    use RefreshDatabase;

    public function test_native_tender_and_non_netting_cash_audit_across_web_pdf_and_roles(): void
    {
        config(['pos.multicurrency_enabled'=>true]);
        $owner = User::factory()->create(['role'=>ShopRole::Owner]);
        $amy = User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        $ben = User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        app(UpdateShopSettings::class)->handle($owner, ['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'Report shop']);
        $product = app(SaveProduct::class)->handle($owner, ['sku'=>'MC','name'=>'Reporting fixture','unit'=>'each','sale_price_minor'=>30,'low_stock_threshold'=>0,'is_active'=>true]);
        app(PostOpeningStock::class)->handle($owner, $this->at(7,'08:00') + ['product_id'=>$product->id,'quantity'=>10,'unit_cost_minor'=>10]);
        $rates = app(PublishExchangeRate::class);
        $rates->handle($owner, ['effective_date'=>'2026-12-07','quote_per_base'=>'2']);
        $rates->handle($owner, ['effective_date'=>'2026-12-08','quote_per_base'=>'4']);
        foreach ([7,8,9] as $day) {
            app(PostTillEntry::class)->handle($amy, $this->at($day,'08:00') + ['kind'=>'opening','amount_minor'=>100,'opening_zwg_minor'=>100]);
        }
        $sales = app(PostSale::class);
        $cash = $this->at(7,'09:00') + ['tender_currency'=>'ZWG','payment_method'=>'cash','lines'=>[
            ['product_id'=>$product->id,'quantity'=>1,'unit_price_minor'=>30],
        ]];
        $quote = $sales->previewZwg($amy, $cash);
        $sales->handle($amy, $cash + ['tender_quote_token'=>$quote['token'],'confirmed_tender_minor'=>60]);
        $cash['payment_method'] = 'ecocash';
        $cash['submission_id'] = (string) Str::uuid();
        $quote = $sales->previewZwg($amy, $cash);
        $wallet = $sales->handle($amy, $cash + ['tender_quote_token'=>$quote['token'],'confirmed_tender_minor'=>60]);
        $sales->handle($ben, $this->at(7,'09:30') + ['tender_currency'=>'USD','payment_method'=>'onemoney','lines'=>[
            ['product_id'=>$product->id,'quantity'=>1,'unit_price_minor'=>17],
        ]]);
        $sales->handle($ben, $this->at(8,'09:00') + ['payment_method'=>'mobile_money','lines'=>[
            ['product_id'=>$product->id,'quantity'=>1,'unit_price_minor'=>11],
        ]]);
        app(PostTillClose::class)->handle($amy, $this->at(7,'18:00') + ['counted_amount_minor'=>90,'counted_zwg_minor'=>180]);
        app(ReversePosting::class)->handle($owner, $this->at(8,'09:30') + ['original_type'=>'sale','original_id'=>$wallet->id,'reason'=>'Fictional wallet reversal']);
        app(PostTillClose::class)->handle($amy, $this->at(8,'18:00') + ['counted_amount_minor'=>110,'counted_zwg_minor'=>80]);
        $rates->handle($owner, ['effective_date'=>'2026-12-07','quote_per_base'=>'20','reason'=>'Revised for new postings']);

        $audit = CashAudit::period('2026-12-07','2026-12-10','USD');
        $this->assertSame(2, $audit['closed']);
        $this->assertSame(1, $audit['open']);
        $this->assertSame(1, $audit['daysWithoutOpening']);
        $this->assertSame('5', (string) $audit['combined']);
        $this->assertSame('20', (string) $audit['totals']['ZWG']['short']);
        $this->assertSame('20', (string) $audit['totals']['ZWG']['over']);
        $this->assertSame(0, $audit['days'][0]['combined']);
        $this->assertSame('2', $audit['days'][0]['quote']);
        $this->assertSame('-60', (string) CurrencyActivity::salesTender('2026-12-08','2026-12-08')['ZWG']['ecocash']['native']);
        $this->assertSame('60', (string) CurrencyActivity::salesTender('2026-12-07','2026-12-10',$amy->id)['ZWG']['ecocash']['native']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $query = '?from=2026-12-07&to=2026-12-10';
        $this->actingAs($owner)->get('/admin'.$query)->assertOk()->assertSee('ZWG / Cash: 60 native; 30 USD recorded value.')
            ->assertSee('USD shortages: 10; overages: 10.')->assertSee('ZWG shortages: 20; overages: 20.')
            ->assertSee('Combined USD variance (complete closes only): 5')->assertSee('2026-12-09: Not closed');
        $this->get('/admin/daily-summary?date=2026-12-07&detail=till')->assertOk()->assertSee('ZWG: expected 160, counted 180, variance 20.')
            ->assertSee('Combined USD variance (saved close rate): 0')->assertSee('1 USD = 2 ZWG.');
        $this->get('/admin/daily-summary?date=2026-12-09&detail=till')->assertOk()->assertSee('Missing count')->assertSee('Not closed.');

        $route = route('pos.reports.period', ['from'=>'2026-12-07','to'=>'2026-12-10','sections'=>['sales','cash','profit']]);
        $pdf = $this->get($route)->assertOk()->assertDownload('shop-report-2026-12-07-to-2026-12-10.pdf')->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        foreach (['ZWG shortages: 20', 'Saved close rate: 1 USD = 2 ZWG', 'Not closed', 'Estimated net profit', 'Native tender by currency and channel'] as $text) {
            $this->assertStringContainsString(mb_convert_encoding($text,'UTF-16BE','UTF-8'), $pdf);
        }
        $this->actingAs($amy)->get('/admin'.$query)->assertOk()->assertSee('ZWG / EcoCash: 60 native')->assertDontSee('USD / OneMoney:')->assertDontSee('ZWG shortages:');
        $this->get($route)->assertForbidden();
        $this->actingAs($ben)->get('/admin'.$query)->assertOk()->assertSee('USD / OneMoney: 17 native')
            ->assertSee('Legacy tender not recorded / Mobile money')->assertDontSee('ZWG / EcoCash:');
        Livewire::test(Dashboard::class)->set('from','2026-12-07')->set('to','2026-12-10')->set('trendGroup','monthly')
            ->assertSee('USD / OneMoney: 17 native')->assertDontSee('ZWG / EcoCash:');
    }

    private function at(int $day, string $time): array
    {
        return ['local_time'=>sprintf('2026-12-%02d %s', $day, $time), 'submission_id'=>(string) Str::uuid()];
    }
}
