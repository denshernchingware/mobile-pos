<?php

namespace Tests\Feature;

use App\Enums\ShopRole;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PanelAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_inactive_and_unassigned_users_cannot_access_panel(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->actingAs(User::factory()->create())->get('/admin')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => ShopRole::Shopkeeper, 'is_active' => false]))
            ->get('/admin')->assertForbidden();
    }

    public function test_owner_can_create_staff_but_shopkeeper_cannot_manage_roles(): void
    {
        $owner = User::factory()->create(['role' => ShopRole::Owner]);
        $this->actingAs($owner)->get('/admin')->assertOk();
        $this->get('/admin/users')->assertOk();

        Livewire::test(ManageUsers::class)->callAction('create', data: [
            'name' => 'Test staff', 'email' => 'staff@example.test',
            'password' => 'local-fixture-secret', 'role' => 'shopkeeper', 'is_active' => true,
        ])->assertHasNoActionErrors();
        $staff = User::where('email', 'staff@example.test')->firstOrFail();
        $this->assertSame(ShopRole::Shopkeeper, $staff->role);
        $this->assertNotSame('local-fixture-secret', $staff->password);

        Livewire::test(ManageUsers::class)->callAction(TestAction::make('edit')->table($staff), data: [
            'name' => $staff->name, 'email' => $staff->email,
            'role' => 'owner', 'is_active' => true,
        ])->assertHasNoActionErrors();
        $this->assertSame(ShopRole::Owner, $staff->fresh()->role);

        $shopkeeper = User::factory()->create(['role' => ShopRole::Shopkeeper]);
        $this->actingAs($shopkeeper)->get('/admin')->assertOk();
        $this->get('/admin/users')->assertForbidden();
        $this->assertFalse($shopkeeper->can('update', $staff));
        $shopkeeper->fill(['role' => ShopRole::Owner])->save();
        $this->assertSame(ShopRole::Shopkeeper, $shopkeeper->fresh()->role);
    }
}
