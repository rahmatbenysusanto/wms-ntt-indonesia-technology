<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserStoreTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['username' => 'admin' . User::count(), 'role' => 'admin']);
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'username' => 'newuser',
            'name' => 'New User',
            'email' => 'newuser@example.com',
            'password' => 'secret1',
            'role' => 'inventory',
        ], $override);
    }

    public function test_creates_fresh_user(): void
    {
        $this->actingAs($this->admin())
            ->post(route('user.store'), $this->payload())
            ->assertRedirect();

        $this->assertDatabaseHas('users', ['username' => 'newuser', 'deleted_at' => null]);
    }

    public function test_reuses_soft_deleted_username(): void
    {
        $old = User::factory()->create(['username' => 'trashed', 'role' => 'inbound']);
        User::where('id', $old->id)->update(['deleted_at' => now()]);

        $this->actingAs($this->admin())
            ->post(route('user.store'), $this->payload([
                'username' => 'trashed',
                'email' => 'trashed-new@example.com',
            ]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(1, User::where('username', 'trashed')->count());
        $this->assertNull(User::where('username', 'trashed')->value('deleted_at'));
    }

    public function test_revives_username_when_email_belongs_to_another_deleted_user(): void
    {
        $a = User::factory()->create(['username' => 'wanted', 'email' => 'a@example.com', 'role' => 'inbound']);
        $b = User::factory()->create(['username' => 'other', 'email' => 'b@example.com', 'role' => 'inbound']);
        User::whereIn('id', [$a->id, $b->id])->update(['deleted_at' => now()]);

        $this->actingAs($this->admin())
            ->post(route('user.store'), $this->payload([
                'username' => 'wanted',
                'email' => 'b@example.com',
            ]))
            ->assertRedirect()
            ->assertSessionHas('success');

        // Original account revived with its id (menu/audit links intact).
        $revived = User::find($a->id);
        $this->assertSame('wanted', $revived->username);
        $this->assertSame('b@example.com', $revived->email);
        $this->assertNull($revived->deleted_at);

        // The other deleted account stays deleted, email parked to free the unique index.
        $other = User::find($b->id);
        $this->assertNotNull($other->deleted_at);
        $this->assertNotSame('b@example.com', $other->email);
    }

    public function test_rejects_username_of_active_user(): void
    {
        User::factory()->create(['username' => 'taken', 'email' => 'taken@example.com', 'role' => 'inbound']);

        $this->actingAs($this->admin())
            ->post(route('user.store'), $this->payload(['username' => 'taken']))
            ->assertRedirect()
            ->assertSessionHas('error');
    }

    public function test_error_names_the_active_user_holding_the_username(): void
    {
        User::factory()->create(['username' => 'taken', 'email' => 'taken@example.com', 'role' => 'inbound']);

        $this->actingAs($this->admin())
            ->post(route('user.store'), $this->payload(['username' => 'taken']))
            ->assertRedirect()
            ->assertSessionHas('error', fn (string $msg) => str_contains($msg, 'taken@example.com'));
    }
}
