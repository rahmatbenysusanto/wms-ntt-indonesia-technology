<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\User;
use App\Models\UserHasMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MenuAssignTest extends TestCase
{
    use RefreshDatabase;

    public function test_packing_list_and_storage_inventory_are_assignable(): void
    {
        $this->migrateMenus();

        foreach (['Packing List', 'Storage Inventory'] as $name) {
            $this->assertDatabaseHas('menu', ['name' => $name, 'type' => 'web']);
        }
    }

    public function test_user_menu_toggle_grants_packing_list(): void
    {
        $this->migrateMenus();

        $user = User::factory()->create(['username' => 'packer', 'role' => 'outbound']);
        $menu = Menu::where('name', 'Packing List')->firstOrFail();

        $this->actingAs(User::factory()->create(['username' => 'boss', 'role' => 'admin']))
            ->postJson(route('user.menu.store'), [
                'type' => 'enable',
                'menuId' => $menu->id,
                'userId' => $user->id,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('user_has_menu', ['user_id' => $user->id, 'menu_id' => $menu->id]);
    }

    private function migrateMenus(): void
    {
        (require base_path('database/migrations/2026_12_07_100001_insert_packing_list_menu.php'))->up();
    }
}
