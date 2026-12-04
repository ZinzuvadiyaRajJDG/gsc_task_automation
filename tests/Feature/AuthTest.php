<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_login_from_every_protected_route(): void
    {
        foreach (['/dashboard', '/clients', '/gsc', '/settings/gsc', '/users', '/settings/automation', '/activity-logs'] as $url) {
            $this->get($url)->assertRedirect('/login');
        }
        $this->get('/')->assertRedirect('/login');
    }

    public function test_login_page_renders_and_there_is_no_public_registration(): void
    {
        $this->get('/login')->assertOk()->assertSee('Sign in');
        $this->get('/register')->assertNotFound();
    }

    public function test_valid_login_logout_and_session_regeneration(): void
    {
        $user = $this->admin(['email' => 'a@example.test']);
        $this->post('/login', ['email' => 'a@example.test', 'password' => 'Test-Password-123'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas('activity_logs', ['event' => 'auth.login', 'status' => 'success', 'user_id' => $user->id]);

        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_invalid_credentials_are_rejected_and_logged_without_the_password(): void
    {
        $this->admin(['email' => 'a@example.test']);
        $this->from('/login')->post('/login', ['email' => 'a@example.test', 'password' => 'wrong-pass'])->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertGuest();
        $log = ActivityLog::where('event', 'auth.login_failed')->first();
        $this->assertNotNull($log);
        $this->assertStringNotContainsString('wrong-pass', json_encode($log->toArray()));
    }

    public function test_validation_errors_for_empty_and_malformed_input(): void
    {
        $this->post('/login', [])->assertSessionHasErrors(['email', 'password']);
        $this->post('/login', ['email' => 'not-an-email', 'password' => 'x'])->assertSessionHasErrors('email');
    }

    public function test_login_is_throttled_after_five_failures(): void
    {
        RateLimiter::clear('x');
        $this->admin(['email' => 'a@example.test']);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'a@example.test', 'password' => 'bad']);
        }
        $res = $this->post('/login', ['email' => 'a@example.test', 'password' => 'Test-Password-123']);
        $res->assertSessionHasErrors('email');
        $this->assertStringContainsString('Too many login attempts', session('errors')->first('email'));
        $this->assertGuest();
    }

    public function test_deactivated_user_cannot_log_in_and_is_ejected_mid_session(): void
    {
        $this->member(['email' => 'm@example.test', 'is_active' => false]);
        $this->post('/login', ['email' => 'm@example.test', 'password' => 'Test-Password-123'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $user = $this->member();
        $this->actingAs($user)->get('/dashboard')->assertOk();
        $user->update(['is_active' => false]);
        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_members_cannot_reach_admin_areas(): void
    {
        $this->actingAs($this->member());
        foreach (['/settings/general', '/settings/gsc', '/settings/gemini', '/users', '/users/create'] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->post('/users', [])->assertForbidden();
        $this->put('/settings/gemini', [])->assertForbidden();
        $this->get('/clients/create')->assertForbidden();
    }

    public function test_admins_can_reach_admin_areas_and_session_cookie_is_http_only(): void
    {
        $this->actingAs($this->admin());
        foreach (['/settings/general', '/settings/gsc', '/settings/gemini', '/users'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->assertTrue(config('session.http_only'));
    }

    public function test_state_changing_forms_carry_a_csrf_token(): void
    {
        $this->get('/login')->assertSee('name="_token"', false);
        $this->actingAs($this->admin());
        $this->get('/users/create')->assertSee('name="_token"', false);
        $this->get('/clients/create')->assertSee('name="_token"', false);
    }

    public function test_passwords_are_hashed(): void
    {
        $user = User::factory()->create(['password' => 'Plain-Text-Pass-1']);
        $this->assertNotSame('Plain-Text-Pass-1', $user->getRawOriginal('password'));
        $this->assertTrue(password_verify('Plain-Text-Pass-1', $user->getRawOriginal('password')));
    }

    public function test_security_headers_are_sent(): void
    {
        $this->get('/login')->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Referrer-Policy');
    }
}
