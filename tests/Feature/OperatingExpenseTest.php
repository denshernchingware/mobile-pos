<?php

namespace Tests\Feature;

use App\Actions\PostOperatingExpense;
use App\Actions\PostTillEntry;
use App\Actions\UpdateShopSettings;
use App\Enums\ShopRole;
use App\Filament\Pages\RecordExpense;
use App\Models\AuditEvent;
use App\Models\OperatingExpense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class OperatingExpenseTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $owner = User::factory()->create(['role' => ShopRole::Owner]);
        app(UpdateShopSettings::class)->handle($owner, ['currency' => 'USD', 'timezone' => 'Africa/Harare', 'till_label' => 'Fixture']);
        $till = app(PostTillEntry::class)->handle($owner, ['kind'=>'opening', 'amount_minor'=>130,
            'local_time'=>'2026-12-09 08:00', 'submission_id'=>(string) Str::uuid()]);
        $data = ['category'=>'transport', 'amount_minor'=>10, 'description'=>'Fixture transport',
            'payment_source'=>'till', 'local_time'=>'2026-12-09 09:00', 'submission_id'=>(string) Str::uuid()];

        return [$owner, $till, $data];
    }

    public function test_two_payment_sources_reduce_profit_but_only_till_expense_reduces_cash(): void
    {
        [$owner, $till, $data] = $this->fixture();
        $staff = User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        $this->actingAs($staff)->get('/admin/record-expense')->assertOk();
        $panel = Livewire::test(RecordExpense::class);
        $data['submission_id'] = $panel->get('submissionId');
        $panel->fillForm(collect($data)->except('submission_id')->all())->call('save')->assertHasNoFormErrors();

        $expense = app(PostOperatingExpense::class)->handle($staff, $data);
        $external = array_replace($data, ['payment_source'=>'external', 'amount_minor'=>15, 'submission_id'=>(string) Str::uuid()]);
        $externalExpense = app(PostOperatingExpense::class)->handle($staff, $external);
        $this->assertSame($externalExpense->id, app(PostOperatingExpense::class)->handle($staff, $external)->id);
        $this->assertEquals(25, OperatingExpense::sum('amount_minor'));
        $this->assertSame(120, $till->expectedMinor());
        $this->assertDatabaseCount('cash_movements', 1);
        $this->assertDatabaseHas('cash_movements', ['source_type'=>'operating_expense', 'source_id'=>$expense->id, 'amount_delta_minor'=>-10]);
        $this->assertDatabaseHas('audit_events', ['subject_id'=>$expense->id, 'action'=>'expenses.posted', 'actor_id'=>$staff->id]);
        $this->assertDatabaseCount('operating_expenses', 2);
    }

    public function test_expense_is_atomic_and_requires_prior_opening_if_paid_from_till(): void
    {
        [$owner, $till, $data] = $this->fixture();
        try {
            app(PostOperatingExpense::class)->handle($owner, array_replace($data, ['local_time'=>'2026-12-09 07:00']));
            $this->fail('Expense used a till that had not opened.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('operating_expenses', 0);
        }
        AuditEvent::creating(fn () => throw new \RuntimeException('Fixture failure'));
        try {
            app(PostOperatingExpense::class)->handle($owner, $data);
            $this->fail('Expected failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Fixture failure', $exception->getMessage());
        }
        $this->assertDatabaseCount('operating_expenses', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertSame(130, $till->expectedMinor());
    }
}
