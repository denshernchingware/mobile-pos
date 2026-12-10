<?php

namespace Tests\Feature;

use App\Actions\PostCashCorrection;
use App\Actions\PostOpeningStock;
use App\Actions\PostStockAdjustment;
use App\Actions\PostStockCount;
use App\Actions\PostTillClose;
use App\Actions\PostTillEntry;
use App\Actions\UpdateShopSettings;
use App\Enums\ShopRole;
use App\Filament\Pages\RecordAdjustment;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class RecordAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    private function actors(): array
    {
        $owner=User::factory()->create(['role'=>ShopRole::Owner]);
        $staff=User::factory()->create(['role'=>ShopRole::Shopkeeper]);
        app(UpdateShopSettings::class)->handle($owner,['currency'=>'USD','timezone'=>'Africa/Harare','till_label'=>'Fixture']);

        return [$owner,$staff];
    }

    public function test_count_difference_posts_once_and_overlapping_old_counts_are_not_applied_twice(): void
    {
        [$owner,$staff]=$this->actors();
        $p=Product::create(['sku'=>'ADJ','name'=>'Fixture','unit'=>'each','sale_price_minor'=>10,'low_stock_threshold'=>0,'is_active'=>true]);
        $opened=app(PostOpeningStock::class)->handle($owner,['product_id'=>$p->id,'quantity'=>13,'unit_cost_minor'=>4,
            'local_time'=>'2026-12-09 08:00','submission_id'=>(string) Str::uuid()]);
        $countData=['product_id'=>$p->id,'counted_quantity'=>12,'local_time'=>'2026-12-09 09:00','submission_id'=>(string) Str::uuid()];
        $older=app(PostStockCount::class)->handle($staff,$countData);
        $latest=app(PostStockCount::class)->handle($staff,array_replace($countData,['local_time'=>'2026-12-09 10:00','submission_id'=>(string) Str::uuid()]));

        $this->actingAs($owner)->get('/admin/record-adjustment')->assertOk();
        $panel=Livewire::test(RecordAdjustment::class);
        $data=['kind'=>'count_discrepancy','stock_count_id'=>$latest->id,'reason'=>'Corroborated count',
            'local_time'=>'2026-12-09 11:00','submission_id'=>$panel->get('submissionId')];
        $panel->fillForm(collect($data)->except('submission_id')->all())->call('save')->assertHasNoFormErrors();
        $adjustment=app(PostStockAdjustment::class)->handle($owner,$data);
        $this->assertDatabaseCount('stock_adjustments',1);
        $this->assertEquals(12,$p->stockMovements()->sum('quantity_delta'));
        $this->assertSame(13,$opened->fresh()->quantity);
        $this->assertSame(-1,$latest->fresh()->variance_quantity);
        $this->assertDatabaseHas('audit_events',['action'=>'inventory.adjusted','subject_id'=>$adjustment->id,'reason'=>'Corroborated count']);

        try {
            app(PostStockAdjustment::class)->handle($owner,array_replace($data,[
                'stock_count_id'=>$older->id,'submission_id'=>(string) Str::uuid()]));
            $this->fail('An overlapping older discrepancy was accepted.');
        } catch (ValidationException) {
            $this->assertEquals(12,$p->stockMovements()->sum('quantity_delta'));
        }

        $this->actingAs($staff)->get('/admin/record-adjustment')->assertForbidden();
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        app(PostStockAdjustment::class)->handle($staff,$data);
    }

    public function test_cash_correction_keeps_source_and_closed_snapshot_and_is_idempotent(): void
    {
        [$owner,$staff]=$this->actors();
        $till=app(PostTillEntry::class);
        $old=$till->handle($staff,['kind'=>'opening','amount_minor'=>100,'local_time'=>'2026-12-08 08:00','submission_id'=>(string) Str::uuid()]);
        $movement=$till->handle($staff,['kind'=>'deposit','amount_minor'=>30,'description'=>'Original deposit','local_time'=>'2026-12-08 10:00','submission_id'=>(string) Str::uuid()]);
        $close=app(PostTillClose::class)->handle($staff,['counted_amount_minor'=>70,'local_time'=>'2026-12-08 17:00','submission_id'=>(string) Str::uuid()]);
        $new=$till->handle($staff,['kind'=>'opening','amount_minor'=>90,'local_time'=>'2026-12-09 08:00','submission_id'=>(string) Str::uuid()]);
        $data=['original_movement_id'=>$movement->id,'correct_amount_minor'=>20,'reason'=>'Confirmed difference not in opening',
            'local_time'=>'2026-12-09 09:00','submission_id'=>(string) Str::uuid()];
        $action=app(PostCashCorrection::class);
        $posted=$action->handle($owner,$data);
        $this->assertSame($posted->id,$action->handle($owner,$data)->id);
        $this->assertSame(-30,$movement->fresh()->amount_delta_minor);
        $this->assertSame(70,$close->fresh()->expected_amount_minor);
        $this->assertSame(100,$new->expectedMinor());
        $this->assertDatabaseCount('cash_movements',2);
        $this->assertDatabaseHas('audit_events',['action'=>'till.corrected','subject_id'=>$posted->id,'actor_id'=>$owner->id]);
        try {
            $action->handle($owner,array_replace($data,['submission_id'=>(string) Str::uuid()]));
            $this->fail('Second correction of the same original accepted.');
        } catch (ValidationException) {
            $this->assertSame(100,$new->expectedMinor());
        }
    }
}
