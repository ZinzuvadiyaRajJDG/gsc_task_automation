<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $o = []): array
    {
        return $o + ['name' => 'New Person', 'email' => 'new@example.test', 'role' => 'member', 'password' => 'Str0ng-Passphrase', 'password_confirmation' => 'Str0ng-Passphrase'];
    }

    public function test_admin_creates_a_user_with_hashed_password(): void
    {
        $this->actingAs($this->admin())->post('/users', $this->payload())->assertRedirect('/users');
        $u = User::where('email', 'new@example.test')->first();
        $this->assertSame('member', $u->role);
        $this->assertTrue($u->is_active);
        $this->assertNotSame('Str0ng-Passphrase', $u->getRawOriginal('password'));
        $this->assertDatabaseHas('activity_logs', ['event' => 'user.created']);
        $this->assertStringNotContainsString('Str0ng', json_encode(\App\Models\ActivityLog::all()->toArray()));
    }

    public function test_password_rules_and_duplicates_are_enforced(): void
    {
        $this->actingAs($admin = $this->admin());
        $this->post('/users', $this->payload(['password' => 'short', 'password_confirmation' => 'short']))->assertSessionHasErrors('password');
        $this->post('/users', $this->payload(['password' => 'alllowercase123', 'password_confirmation' => 'alllowercase123']))->assertSessionHasErrors('password');
        $this->post('/users', $this->payload(['password_confirmation' => 'different']))->assertSessionHasErrors('password');
        $this->post('/users', $this->payload(['email' => $admin->email]))->assertSessionHasErrors('email');
        $this->post('/users', $this->payload(['role' => 'superuser']))->assertSessionHasErrors('role');
        $this->assertSame(1, User::count());
    }

    public function test_members_cannot_manage_users(): void
    {
        $m = $this->member();
        $other = $this->member();
        $this->actingAs($m)->post('/users', $this->payload())->assertForbidden();
        $this->patch("/users/{$other->id}/active")->assertForbidden();
        $this->put("/users/{$other->id}", $this->payload())->assertForbidden();
    }

    public function test_deactivate_and_reactivate_and_cannot_deactivate_self(): void
    {
        $admin = $this->admin();
        $m = $this->member();
        $this->actingAs($admin)->patch("/users/{$m->id}/active")->assertRedirect();
        $this->assertFalse($m->fresh()->is_active);
        $this->patch("/users/{$m->id}/active");
        $this->assertTrue($m->fresh()->is_active);
        $this->patch("/users/{$admin->id}/active")->assertForbidden();
    }

    public function test_the_last_active_admin_cannot_be_demoted(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->put("/users/{$admin->id}", $this->payload(['email' => $admin->email, 'role' => 'member', 'password' => '', 'password_confirmation' => '']))->assertSessionHasErrors('role');
        $this->assertSame('admin', $admin->fresh()->role);
    }

    public function test_update_keeps_password_when_blank_and_changes_when_given(): void
    {
        $admin = $this->admin();
        $m = $this->member();
        $old = $m->getRawOriginal('password');
        $this->actingAs($admin)->put("/users/{$m->id}", $this->payload(['email' => $m->email, 'password' => '', 'password_confirmation' => '']))->assertRedirect('/users');
        $this->assertSame($old, $m->fresh()->getRawOriginal('password'));
        $this->put("/users/{$m->id}", $this->payload(['email' => $m->email]));
        $this->assertNotSame($old, $m->fresh()->getRawOriginal('password'));
    }

    public function test_list_filters(): void
    {
        $this->actingAs($this->admin(['name' => 'Alice Admin']));
        $this->member(['name' => 'Bob Member']);
        $this->member(['name' => 'Cara Gone', 'is_active' => false]);
        $this->get('/users?search=Bob')->assertSee('Bob Member')->assertDontSee('Cara Gone');
        $this->get('/users?active=0')->assertSee('Cara Gone')->assertDontSee('Bob Member');
        $this->get('/users?role=admin')->assertSee('Alice Admin')->assertDontSee('Bob Member');
    }
}
