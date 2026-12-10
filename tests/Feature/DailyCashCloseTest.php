<?php

namespace Tests\Feature;

use App\Actions\PostOperatingExpense;
use App\Actions\PostTillClose;
use App\Actions\PostTillEntry;
use App\Actions\UpdateShopSettings;
use App\Enums\ShopRole;
use App\Filament\Pages\DailyCashClose;
use App\Models\TillClose;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class DailyCashCloseTest extends TestCase
{
    use RefreshDatabase;

    public function test_close_keeps_immutable_observation_and_blocks_late_posting_but_allows_replay(): void
    {
        $owner = User::factory()->create(['role'=>ShopRole::Owner]);
        $actor = User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        app(UpdateShopSettings::class)->handle($owner, ['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'Fixture']);
        $tillAction = app(PostTillEntry::class);
        $till = $tillAction->handle($actor, ['kind'=>'opening','amount_minor'=>130,
            'local_time'=>'2026-12-08 08:00','submission_id'=>(string) Str::uuid()]);
        $expense = ['category'=>'transport','amount_minor'=>10,'description'=>'Fixture','payment_source'=>'till',
            'local_time'=>'2026-12-08 09:00','submission_id'=>(string) Str::uuid()];
        $posted = app(PostOperatingExpense::class)->handle($actor, $expense);

        $this->actingAs($actor)->get('/admin/daily-cash-close')->assertOk();
        $component = Livewire::test(DailyCashClose::class);
        $close = ['counted_amount_minor'=>115,'local_time'=>'2026-12-08 17:00','submission_id'=>$component->get('submissionId')];
        $component->fillForm(collect($close)->except('submission_id')->all())->call('save')->assertHasNoFormErrors();
        $saved = app(PostTillClose::class)->handle($actor, $close);
        $this->assertSame(120, $saved->expected_amount_minor);
        $this->assertSame(115, $saved->counted_amount_minor);
        $this->assertSame(-5, $saved->variance_minor);
        $this->assertSame($actor->id, $saved->actor_id);
        $this->assertSame(120, $till->expectedMinor());
        $this->assertDatabaseCount('cash_movements', 1);
        $this->assertDatabaseCount('till_closes', 1);
        $this->assertSame($posted->id, app(PostOperatingExpense::class)->handle($actor, $expense)->id);
        $this->get('/admin/daily-cash-close')->assertOk()->assertSee('difference -5');

        foreach (['till', 'external'] as $source) {
            try {
                app(PostOperatingExpense::class)->handle($actor, array_replace($expense, [
                    'submission_id'=>(string) Str::uuid(),'payment_source'=>$source,
                ]));
                $this->fail('New posting on closed day accepted.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('closed', $e->getMessage());
            }
        }
        $next = $tillAction->handle($actor, ['kind'=>'opening','amount_minor'=>55,
            'local_time'=>'2026-12-09 08:00','submission_id'=>(string) Str::uuid()]);
        $reconciled = app(PostTillClose::class)->handle($actor, ['counted_amount_minor'=>55,
            'local_time'=>'2026-12-09 17:00','submission_id'=>(string) Str::uuid()]);
        $this->assertSame($next->id, $reconciled->till_day_id);
        $this->assertSame(0, $reconciled->variance_minor);
        $this->expectException(\LogicException::class);
        $saved->update(['counted_amount_minor'=>120]);
    }
}
