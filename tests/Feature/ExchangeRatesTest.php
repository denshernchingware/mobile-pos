<?php

namespace Tests\Feature;

use App\Actions\{PublishExchangeRate, UpdateShopSettings};
use App\Enums\{PostingCurrency, ShopRole};
use App\Filament\Pages\ExchangeRates as RatesPage;
use App\Models\{AuditEvent, ExchangeRate, User};
use App\Support\ExchangeRates;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ExchangeRatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_publish_revise_and_review_dated_rates_through_filament(): void
    {
        $owner = $this->usdShop();
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->get('/admin/exchange-rates')->assertOk()->assertSee('No rates have been published.');

        $date = '2026-12-09';
        $form = Livewire::test(RatesPage::class)
            ->fillForm(['effective_date' => $date, 'quote_per_base' => '20.50000000'])
            ->call('save')->assertHasNoErrors();
        $old = app(ExchangeRates::class)->quote(PostingCurrency::ZWG, '2026-12-10');
        $this->assertSame('20.5', $old->quotePerBase);
        $this->assertSame(2050, $old->fromBaseMinor(100));
        $this->assertSame(100, $old->toBaseMinor(2050));

        $form->fillForm(['effective_date' => $date, 'quote_per_base' => '21'])
            ->call('save')->assertHasErrors('data.reason');
        $form->fillForm(['reason' => 'Correct transcription'])
            ->call('save')->assertHasNoErrors();
        $form->fillForm(['effective_date' => $date, 'quote_per_base' => '21.000'])
            ->call('save')->assertHasNoErrors();
        $this->assertDatabaseCount('exchange_rates', 2);
        $this->assertSame('20.5', ExchangeRate::query()->findOrFail($old->exchangeRateId)->quote_per_base);
        $this->assertSame('20.5', $old->snapshot()['quote_per_base']);
        $this->assertSame(2050, $old->fromBaseMinor(100));
        $quote = app(ExchangeRates::class)->quote(PostingCurrency::ZWG, $date);
        $this->assertSame('21', $quote->quotePerBase);
        $this->assertSame(2, $quote->snapshot()['version']);
        $this->assertSame(2100, $quote->fromBaseMinor(100));
        $audit = AuditEvent::query()->where('action', 'exchange_rate.revised')->sole();
        $this->assertSame($owner->id, $audit->actor_id);
        $this->assertSame('Correct transcription', $audit->reason);
        $this->assertSame('20.5', $audit->before['quote_per_base']);
        $this->assertSame('21', $audit->after['quote_per_base']);
        $this->get('/admin/exchange-rates')->assertOk()->assertSee('1 USD = 21 ZWG (version 2)')->assertSee('1 USD = 20.5 ZWG (version 1)');

        $staff = User::factory()->create(['role' => ShopRole::Shopkeeper]);
        $this->actingAs($staff)->get('/admin/exchange-rates')->assertForbidden();
        $this->expectException(AuthorizationException::class);
        app(PublishExchangeRate::class)->handle($staff, ['effective_date' => $date, 'quote_per_base' => '22']);
    }

    public function test_lookup_uses_effective_shop_date_and_rounds_signed_ties_with_no_floats(): void
    {
        $owner = $this->usdShop();
        $rates = app(ExchangeRates::class);
        $write = app(PublishExchangeRate::class);
        $usd = $rates->quote(PostingCurrency::USD, '2026-12-09');
        $this->assertSame(PHP_INT_MAX, $usd->toBaseMinor(PHP_INT_MAX));
        $this->assertNull($usd->exchangeRateId);
        foreach (['0', '-2', '1e2', '1.000000001', 2.5] as $invalid) {
            try {
                $write->handle($owner, ['effective_date' => '2026-12-09', 'quote_per_base' => $invalid]);
                $this->fail('Invalid decimal rate was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('quote_per_base', $exception->errors());
            }
        }
        $write->handle($owner, ['effective_date' => '2026-12-15', 'quote_per_base' => '2.5']);
        $write->handle($owner, ['effective_date' => '2026-12-09', 'quote_per_base' => '2']);
        $this->assertSame('2', $rates->quote(PostingCurrency::ZWG, '2026-12-14')->quotePerBase);
        $this->assertSame('2.5', $rates->quote(PostingCurrency::ZWG, '2026-12-15')->quotePerBase);
        $this->assertSame(1, $rates->quote(PostingCurrency::ZWG, '2026-12-09')->toBaseMinor(1));
        $this->assertSame(-1, $rates->quote(PostingCurrency::ZWG, '2026-12-09')->toBaseMinor(-1));
        $this->assertSame(3, $rates->quote(PostingCurrency::ZWG, '2026-12-15')->fromBaseMinor(1));
        $this->assertSame(-3, $rates->quote(PostingCurrency::ZWG, '2026-12-15')->fromBaseMinor(-1));
        try {
            $rates->quote(PostingCurrency::ZWG, '2026-12-15')->fromBaseMinor(PHP_INT_MAX);
            $this->fail('Overflow must fail validation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount_minor', $exception->errors());
        }
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('No USD to ZiG exchange rate');
        $rates->quote(PostingCurrency::ZWG, '2026-12-08');
    }

    private function usdShop(): User
    {
        $owner = User::factory()->create(['role' => ShopRole::Owner]);
        app(UpdateShopSettings::class)->handle($owner, ['currency' => 'USD', 'timezone' => 'Africa/Harare', 'till_label' => 'Till']);

        return $owner;
    }
}
