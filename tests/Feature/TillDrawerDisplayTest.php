<?php

namespace Tests\Feature;

use App\Actions\{PostOperatingExpense, PostTillEntry, PublishExchangeRate, UpdateShopSettings};
use App\Enums\ShopRole;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TillDrawerDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_native_drawers_show_both_balances_and_distinguish_unopened_from_zero(): void
    {
        config(['pos.multicurrency_enabled'=>true]);
        $this->travelTo(CarbonImmutable::parse('2026-12-09 13:00', 'Africa/Harare'));
        $owner = User::factory()->create(['role'=>ShopRole::Owner]);
        $staff = User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        app(UpdateShopSettings::class)->handle($owner, ['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'Till']);
        $url = '/admin/till-register';
        $this->actingAs($owner)->get($url)->assertOk()->assertSee('USD Cash')->assertSee('ZiG Cash')->assertSee('No opening count');
        $this->actingAs($staff)->get($url)->assertOk()->assertSee('USD Cash')->assertSee('ZiG Cash');

        $till = app(PostTillEntry::class);
        $till->handle($staff, $this->at('08:00') + ['kind'=>'opening', 'amount_minor'=>1200,'opening_zwg_minor'=>0]);
        $this->get($url)->assertOk()->assertSee('12.00 USD')->assertSee('0.00 ZWG')->assertDontSee('No opening count');
        app(PublishExchangeRate::class)->handle($owner, ['effective_date'=>'2026-12-09','quote_per_base'=>'2']);
        $till->handle($staff, $this->at('09:00') + ['kind'=>'addition','currency'=>'ZWG','amount_minor'=>375,'description'=>'Local float']);
        $till->handle($staff, $this->at('10:00') + ['kind'=>'withdrawal','currency'=>'USD','amount_minor'=>25,'description'=>'Till withdrawal']);
        app(PostOperatingExpense::class)->handle($staff, $this->at('11:00') + ['payment_source'=>'external','payment_channel'=>'ecocash',
            'payment_currency'=>'ZWG','category'=>'other','amount_minor'=>900,'description'=>'Electronic payment']);
        $response = $this->get($url)->assertOk()->assertSee('Cash in')->assertSee('Cash out')->assertDontSee('EcoCash');
        $dom = \Dom\HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
        $expected = $dom->querySelectorAll('.pos-cash-drawers .pos-cash-expected');
        $this->assertCount(2, $expected);
        $this->assertSame('11.75 USD', trim($expected->item(0)->textContent));
        $this->assertSame('3.75 ZWG', trim($expected->item(1)->textContent));

        config(['pos.multicurrency_enabled'=>false]);
        $this->get($url)->assertOk()->assertSee('Expected cash for 2026-12-09: 1,175 USD minor units')->assertDontSee('USD Cash')->assertDontSee('ZiG Cash');
    }

    private function at(string $time): array
    {
        return ['local_time'=>'2026-12-09 '.$time,'submission_id'=>(string) Str::uuid()];
    }
}
