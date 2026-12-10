<?php

namespace Tests\Feature;

use App\Actions\{PostCashCorrection, PostTillClose, PostTillEntry, PublishExchangeRate, UpdateShopSettings};
use App\Enums\{PostingCurrency, ShopRole};
use App\Filament\Pages\{DailyCashClose, TillRegister};
use App\Models\{CashMovement, TillClose, TillDay, User};
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class NativeTillTest extends TestCase
{
    use RefreshDatabase;

    public function test_filament_keeps_native_cash_separate_and_freezes_close_rate(): void
    {
        [$owner, $staff] = $this->shop();
        config(['pos.multicurrency_enabled' => true]);
        $this->actingAs($staff);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $form = Livewire::test(TillRegister::class)->set('data.kind', 'opening');
        $form->assertSee('Opening ZiG count')->fillForm([
            'kind' => 'opening', 'amount_minor' => 100, 'opening_zwg_minor' => 0, 'local_time' => '2026-12-09 08:00',
        ])->call('save')->assertHasNoErrors();

        $till = TillDay::query()->sole();
        $this->assertSame(0, $till->opening_zwg_minor);
        $this->assertTrue($till->tracksZwg());

        $entry = app(PostTillEntry::class);
        $movementForm = Livewire::test(TillRegister::class)->set('data.kind', 'addition');
        $movementInput = $this->entry('addition', '09:00', 2050) + ['currency'=>'ZWG'];
        $movementInput['submission_id'] = $movementForm->get('submissionId');
        $movementForm->fillForm(collect($movementInput)->except('submission_id')->all())->call('save')->assertHasErrors('data.currency');
        $this->assertDatabaseCount('cash_movements', 0);
        $rate = app(PublishExchangeRate::class)->handle($owner, ['effective_date'=>'2026-12-09','quote_per_base'=>'20.5']);
        $movementForm->call('save')->assertHasNoErrors();
        $posted = CashMovement::query()->sole();
        $this->assertSame(2050, $posted->native_amount_delta_minor);
        $this->assertSame(100, $posted->amount_delta_minor);
        $this->assertSame($rate->id, $posted->exchange_rate_snapshot['exchange_rate_id']);
        $this->assertSame($posted->id, $entry->handle($staff, $movementInput)->id);
        $this->invalid('kind', fn () => $entry->handle($staff, array_replace($movementInput, ['currency'=>'USD'])));
        $this->invalid('original_movement_id', fn () => app(PostCashCorrection::class)->handle($owner, [
            'original_movement_id'=>$posted->id, 'correct_amount_minor'=>100, 'submission_id'=>(string) Str::uuid(),
            'local_time'=>'2026-12-09 09:30', 'reason'=>'Correct cash',
        ]));
        $entry->handle($staff, $this->entry('addition', '09:40', 20));
        $this->assertSame(120, $till->expectedMinor());
        $this->assertSame(2050, $till->expectedFor(PostingCurrency::ZWG));

        $closeForm = Livewire::test(DailyCashClose::class);
        $closeInput = ['local_time'=>'2026-12-09 10:00', 'counted_amount_minor'=>110, 'submission_id'=>$closeForm->get('submissionId')];
        $closeForm->assertSee('Physically counted ZiG')->fillForm(collect($closeInput)->except('submission_id')->all())
            ->call('save')->assertHasErrors('data.counted_zwg_minor');
        $this->assertDatabaseCount('till_closes', 0);
        $closeForm->set('data.counted_zwg_minor', '0')->call('save')->assertHasNoErrors();
        $close = TillClose::query()->sole();
        $this->assertSame(-10, $close->variance_minor);
        $this->assertSame(-2050, $close->variance_zwg_minor);
        $this->assertSame(-110, $close->combined_base_variance_minor);
        $this->assertSame($rate->id, $close->exchange_rate_snapshot['exchange_rate_id']);
        $this->assertSame(0, $close->counted_zwg_minor);
        $this->get('/admin/daily-cash-close')->assertOk()->assertSee('Combined difference: -110 USD minor units');
        $this->assertDatabaseCount('cash_movements', 2);

        app(PublishExchangeRate::class)->handle($owner, ['effective_date'=>'2026-12-09','quote_per_base'=>'25','reason'=>'New market entry']);
        $closeAction = app(PostTillClose::class);
        $this->assertSame($close->id, $closeAction->handle($staff, $closeInput + ['counted_zwg_minor'=>0])->id);
        $this->assertSame('20.5', $close->refresh()->exchange_rate_snapshot['quote_per_base']);
        $this->assertSame($posted->id, $entry->handle($staff, $movementInput)->id);
        $this->invalid('counted_amount_minor', fn () => $closeAction->handle($staff, $closeInput + ['counted_zwg_minor'=>1]));
        $this->invalid('local_time', fn () => $entry->handle($staff, $this->entry('addition', '11:00', 5)));
        $this->assertDatabaseCount('till_closes', 1);
        $this->assertDatabaseCount('cash_movements', 2);

        config(['pos.multicurrency_enabled'=>false]);
        $this->assertSame($close->id, $closeAction->handle($staff, $closeInput + ['counted_zwg_minor'=>0])->id);
        $this->assertSame($posted->id, $entry->handle($staff, $movementInput)->id);
        $this->invalid('counted_amount_minor', fn () => $closeAction->handle($staff, $closeInput + ['counted_zwg_minor'=>1]));
        $this->invalid('kind', fn () => $entry->handle($staff, array_replace($movementInput, ['amount_minor'=>15])));
        $this->assertDatabaseCount('till_closes', 1);
        $this->assertDatabaseCount('cash_movements', 2);
    }

    public function test_guard_cannot_close_an_active_zig_day_as_usd_only(): void
    {
        [, $staff] = $this->shop();
        $action = app(PostTillEntry::class);
        $opening = $this->entry('opening', '08:00', 100);
        config(['pos.multicurrency_enabled'=>false]);
        $this->invalid('opening_zwg_minor', fn () => $action->handle($staff, $opening + ['opening_zwg_minor'=>0]));
        $this->assertDatabaseCount('till_days', 0);
        config(['pos.multicurrency_enabled'=>true]);
        $till = $action->handle($staff, $opening + ['opening_zwg_minor'=>0]);
        $this->assertSame($till->id, $action->handle($staff, $opening + ['opening_zwg_minor'=>0])->id);
        $this->invalid('kind', fn () => $action->handle($staff, $opening));
        $close = app(PostTillClose::class);
        $counts = ['local_time'=>'2026-12-09 10:00', 'counted_amount_minor'=>100, 'submission_id'=>(string) Str::uuid()];
        $this->invalid('currency', fn () => $close->handle($staff, $counts + ['counted_zwg_minor'=>0]));
        config(['pos.multicurrency_enabled'=>false]);
        $this->assertSame($till->id, $action->handle($staff, $opening + ['opening_zwg_minor'=>0])->id);
        $this->invalid('kind', fn () => $action->handle($staff, $opening + ['opening_zwg_minor'=>1]));
        $this->invalid('counted_zwg_minor', fn () => $close->handle($staff, $counts));
        $this->invalid('counted_zwg_minor', fn () => $close->handle($staff, $counts + ['counted_zwg_minor'=>0]));
        $this->invalid('currency', fn () => $action->handle($staff, $this->entry('addition', '09:00', 100) + ['currency'=>'ZWG']));
        $this->assertDatabaseCount('till_closes', 0);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_close_rejects_cash_total_outside_supported_integer_range(): void
    {
        [, $staff] = $this->shop();
        $till = app(PostTillEntry::class)->handle($staff, $this->entry('opening', '08:00', 1));
        // Inject a bound ledger value to exercise overflow without thousands of posting calls.
        $till->movements()->create([
            'kind'=>'addition', 'amount_delta_minor'=>PHP_INT_MAX, 'actor_id'=>$staff->id,
            'occurred_at'=>'2026-12-09 07:00:00', 'recorded_at'=>'2026-12-09 07:00:00',
        ]);
        $this->invalid('counted_amount_minor', fn () => app(PostTillClose::class)->handle($staff, [
            'local_time'=>'2026-12-09 10:00', 'counted_amount_minor'=>0, 'submission_id'=>(string) Str::uuid(),
        ]));
        $this->assertDatabaseCount('till_closes', 0);
    }

    private function entry(string $kind, string $time, int $amount): array
    {
        return ['kind'=>$kind, 'local_time'=>'2026-12-09 '.$time, 'amount_minor'=>$amount,
            'submission_id'=>(string) Str::uuid(), 'description'=>'Test till entry'];
    }

    private function shop(): array
    {
        $owner = User::factory()->create(['role'=>ShopRole::Owner]);
        $staff = User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        app(UpdateShopSettings::class)->handle($owner, ['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'Test till']);

        return [$owner, $staff];
    }

    private function invalid(string $field, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected validation: '.$field);
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }
}
