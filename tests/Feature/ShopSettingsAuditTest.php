<?php

namespace Tests\Feature;

use App\Actions\RecordAuditEvent;
use App\Enums\ShopRole;
use App\Filament\Pages\ShopSettings;
use App\Models\AuditEvent;
use App\Models\ShopSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ShopSettingsAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_saves_settings_and_can_see_attributed_history(): void
    {
        $owner = User::factory()->create(['role' => ShopRole::Owner]);
        $this->actingAs($owner)->get('/admin/shop-settings')->assertOk();

        Livewire::test(ShopSettings::class)->fillForm([
            'currency' => 'usd', 'timezone' => 'Africa/Harare', 'till_label' => 'Fixture till',
        ])->call('save')->assertHasNoFormErrors();

        $this->assertSame('USD', ShopSetting::findOrFail(1)->currency);
        $event = AuditEvent::query()->sole();
        $this->assertSame($owner->id, $event->actor_id);
        $this->assertNull($event->before['currency']);
        $this->assertSame('Fixture till', $event->after['till_label']);
        $this->get('/admin/audit-history')->assertOk()->assertSee('Fixture till')->assertSee($owner->name);

        Livewire::test(ShopSettings::class)->call('save')->assertHasNoFormErrors();
        $this->assertDatabaseCount('audit_events', 1);
        Livewire::test(ShopSettings::class)->fillForm(['timezone' => 'Bad/Zone'])
            ->call('save')->assertHasFormErrors(['timezone']);
        $this->assertDatabaseCount('audit_events', 1);

        $shopkeeper = User::factory()->create(['role' => ShopRole::Shopkeeper]);
        $this->actingAs($shopkeeper)->get('/admin/shop-settings')->assertForbidden();
        $this->get('/admin/audit-history')->assertForbidden();
    }

    public function test_audit_distinguishes_shop_business_date_occurrence_and_recording(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 06:00:00', 'UTC'));
        $user = User::factory()->create();
        $event = app(RecordAuditEvent::class)->handle($user, 'fixture.event', 'fixture', 4,
            CarbonImmutable::parse('2026-12-09 22:30:00', 'UTC'), 'Africa/Harare', reason: 'Fixture event')->fresh();
        $this->assertSame('2026-12-10', $event->business_date);
        $this->assertSame('2026-12-09 22:30:00', $event->occurred_at->utc()->toDateTimeString());
        $this->assertSame('2026-12-11 06:00:00', $event->recorded_at->utc()->toDateTimeString());
        $this->expectException(\LogicException::class);
        $event->delete();
    }
}
