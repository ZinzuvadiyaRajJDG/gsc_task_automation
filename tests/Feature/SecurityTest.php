<?php

namespace Tests\Feature;

use App\Models\AnalysisRun;
use App\Models\AutomationCycle;
use App\Models\Client;
use App\Models\SeoTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Step 35: security regression tests (authn/authz, isolation, headers, secrets, rendering, hardening files). */
class SecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_responses_carry_a_strict_csp_and_hardening_headers(): void
    {
        $res = $this->get('/login')->assertOk();
        $csp = $res->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);
        $this->assertDoesNotMatchRegularExpression("/script-src[^;]*unsafe-inline/", $csp, 'scripts must not allow inline code');
        $this->assertStringContainsString("object-src 'none'", $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
        $this->assertStringContainsString("base-uri 'self'", $csp);
        $res->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_no_view_contains_an_inline_script_or_third_party_asset(): void
    {
        $dir = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS));
        foreach ($dir as $f) {
            $src = file_get_contents($f->getPathname());
            $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)/i', $src, $f->getPathname().' has an inline <script> (blocked by the CSP)');
            $this->assertDoesNotMatchRegularExpression('/\son(click|load|error|change|submit)\s*=/i', $src, $f->getPathname().' has an inline event handler');
            $this->assertDoesNotMatchRegularExpression('/<(script|link)[^>]+(src|href)="https?:\/\/(?!localhost)/i', $src, $f->getPathname().' loads a third-party asset');
        }
    }

    public function test_session_cookie_is_http_only_and_same_site(): void
    {
        $this->admin(['email' => 'c@example.test']);
        $res = $this->post('/login', ['email' => 'c@example.test', 'password' => 'Test-Password-123']);
        $cookie = collect($res->headers->getCookies())->first(fn ($c) => str_contains($c->getName(), 'session'));
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
    }

    public function test_production_defaults_are_safe(): void
    {
        $env = str_replace("", '', file_get_contents(base_path('.env.example')));
        $this->assertMatchesRegularExpression('/^APP_DEBUG=false$/m', $env);
        $this->assertMatchesRegularExpression('/^APP_ENV=production$/m', $env);
        $this->assertMatchesRegularExpression('/^SESSION_ENCRYPT=true$/m', $env);
        $this->assertMatchesRegularExpression('/^SESSION_SECURE_COOKIE=true$/m', $env);
        $this->assertStringNotContainsString('AIza', $env);
        $this->assertDoesNotMatchRegularExpression('/^(LOCAL_ADMIN_PASSWORD|GEMINI_API_KEY|GOOGLE_CLIENT_SECRET)=.+$/m', $env, '.env.example must not carry secrets');
    }

    public function test_env_and_secret_files_are_git_ignored_and_blocked_by_htaccess(): void
    {
        $ignore = file_get_contents(base_path('.gitignore'));
        foreach (['.env', '*.log', '/.local-db/', '/storage/*.key'] as $needle) {
            $this->assertStringContainsString($needle, $ignore);
        }
        $root = file_get_contents(base_path('.htaccess'));
        $this->assertStringContainsString('public/$1', $root);
        $this->assertStringContainsString('storage', $root);
        $this->assertMatchesRegularExpression('/\\\\\.\(\?!well-known/', $root);
        $pub = file_get_contents(public_path('.htaccess'));
        $this->assertStringContainsString('well-known', $pub);
        $this->assertFileDoesNotExist(public_path('.env'));
        $this->assertFileDoesNotExist(public_path('storage'), 'no public storage symlink is needed; nothing private is exposed');
    }

    public function test_every_route_except_login_requires_authentication(): void
    {
        $open = ['login', 'login.store', 'up'];
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();
            $uri = $route->uri();
            if (in_array($name, $open, true) || str_starts_with($uri, '_') || $uri === 'up' || str_starts_with($uri, 'storage')) {
                continue;
            }
            $this->assertTrue(
                collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && ($m === 'auth' || str_starts_with($m, 'auth:'))),
                "Route {$uri} ({$name}) is not behind authentication"
            );
            $checked++;
        }
        $this->assertGreaterThan(40, $checked);
    }

    public function test_every_settings_and_user_route_is_admin_only(): void
    {
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (str_starts_with($uri, 'settings/') || str_starts_with($uri, 'users')) {
                $this->assertContains('admin', $route->gatherMiddleware(), "{$uri} must be admin-only");
            }
        }
    }

    public function test_state_changing_requests_use_post_put_patch_delete_only(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (in_array('GET', $route->methods(), true) && preg_match('~/(delete|destroy|toggle|approve|reject|retry|run|generate|disconnect)\b~', $route->uri())) {
                $this->fail("GET route {$route->uri()} looks state-changing");
            }
        }
        $this->assertTrue(true);
    }

    public function test_csrf_protection_is_active_for_web_requests_and_never_excluded(): void
    {
        // The test harness bypasses token checks, so assert the protection is registered and no route is exempted.
        $groups = $this->app->make(\Illuminate\Contracts\Http\Kernel::class)->getMiddlewareGroups();
        $this->assertTrue(collect($groups['web'] ?? [])->contains(fn ($m) => is_string($m) && preg_match('/Csrf|Forgery/i', $m)), 'CSRF middleware missing from the web group');
        $bootstrap = file_get_contents(base_path('bootstrap/app.php'));
        $this->assertStringNotContainsString('validateCsrfTokens', $bootstrap, 'no CSRF exclusions are allowed');
        $this->assertStringNotContainsString('preventRequestForgery', $bootstrap);
        $this->assertStringContainsString('csrf-token', file_get_contents(resource_path('views/components/layouts/app.blade.php')));
    }

    public function test_cross_client_access_is_denied_for_every_resource_type(): void
    {
        $member = $this->member();
        $mine = $this->client(['name' => 'Mine']);
        $theirs = $this->connectedClient(['name' => 'Theirs']);
        $member->clients()->attach($mine->id);
        $opp = $this->makeOpportunity($theirs);
        $run = $opp->analysisRun;
        $task = SeoTask::create(['client_id' => $theirs->id, 'analysis_run_id' => $run->id, 'seo_opportunity_id' => $opp->id, 'task_uid' => 'TSK-99999', 'title' => 'Hidden task', 'type' => 'click_decline', 'url' => 'https://x.test/a', 'priority' => 'high', 'review_status' => 'pending', 'execution_status' => 'not_started', 'open_key' => 'zz', 'canonical_key' => 'zz', 'metrics' => [], 'original_ai_content' => [], 'current_start' => $run->current_start, 'current_end' => $run->current_end, 'previous_start' => $run->previous_start, 'previous_end' => $run->previous_end]);
        $cycle = AutomationCycle::create(['client_id' => $theirs->id, 'current_start' => '2026-11-27', 'current_end' => '2026-12-03', 'previous_start' => '2026-11-20', 'previous_end' => '2026-11-26', 'method' => 'friday_thursday', 'status' => 'failed']);

        $this->actingAs($member);
        foreach (["/clients/{$theirs->id}", "/clients/{$theirs->id}/edit", "/opportunities/{$opp->id}", "/analysis/{$run->id}", "/tasks/{$task->id}"] as $u) {
            $this->assertContains($this->get($u)->getStatusCode(), [403, 404], "GET {$u} must be denied");
        }
        foreach ([["/opportunities/{$opp->id}/generate", 'post'], ["/analysis/{$run->id}/retry", 'post'], ["/analysis/{$run->id}/advance", 'post'], ["/tasks/{$task->id}/transition", 'post'], ["/clients/{$theirs->id}/gsc/test", 'post'], ["/settings/automation/cycles/{$cycle->id}/retry", 'post']] as [$u, $m]) {
            $this->assertContains($this->$m($u, ['action' => 'approve'])->getStatusCode(), [403, 404], strtoupper($m)." {$u} must be denied");
        }
        $this->assertSame('pending', $task->fresh()->review_status);
        $this->get('/tasks')->assertDontSee('Hidden task');
        $this->get('/activity-logs?client='.$theirs->id)->assertDontSee('Theirs');
    }

    public function test_deactivated_users_are_locked_out_immediately(): void
    {
        $u = $this->member(['is_active' => false]);
        $this->actingAs($u)->get('/dashboard')->assertRedirect('/login');
    }

    public function test_passwords_are_hashed_and_secrets_are_encrypted_at_rest(): void
    {
        $u = $this->admin(['email' => 'h@example.test']);
        $this->assertNotSame('Test-Password-123', \DB::table('users')->where('id', $u->id)->value('password'));
        $this->assertTrue(\Hash::check('Test-Password-123', $u->password));

        $key = $this->readyGemini();
        $raw = \DB::table('application_settings')->where('key', 'gemini.api_key')->value('value');
        $this->assertStringNotContainsString($key, (string) $raw);
        $this->actingAs($u)->get('/settings/gemini')->assertOk()->assertDontSee($key);
    }

    public function test_secrets_never_appear_in_pages_or_logs(): void
    {
        $key = $this->readyGemini();
        $this->actingAs($this->admin());
        foreach (['/settings/gemini', '/settings/gsc', '/settings/general', '/activity-logs', '/settings/automation', '/dashboard'] as $u) {
            $this->get($u)->assertOk()->assertDontSee($key);
        }
        $this->assertStringNotContainsString($key, json_encode(\DB::table('activity_logs')->get()));
        $this->assertStringNotContainsString($key, json_encode(\DB::table('ai_request_logs')->get()));
    }

    public function test_user_supplied_text_is_escaped_in_every_new_page(): void
    {
        $this->actingAs($this->admin());
        $evil = '<img src=x onerror=alert(1)>';
        $c = $this->connectedClient(['name' => $evil, 'automation_enabled' => true]);
        AutomationCycle::create(['client_id' => $c->id, 'current_start' => '2026-11-27', 'current_end' => '2026-12-03', 'previous_start' => '2026-11-20', 'previous_end' => '2026-11-26', 'method' => 'friday_thursday', 'status' => 'failed', 'reason' => $evil]);
        app(\App\Services\ActivityLogger::class)->log('client.created', 'info', $evil, ['x' => $evil], $c);
        foreach (['/settings/automation', '/activity-logs', '/clients', '/dashboard'] as $u) {
            $this->get($u)->assertOk()->assertDontSee($evil, false);
        }
    }

    public function test_login_error_does_not_reveal_whether_an_email_exists(): void
    {
        $this->admin(['email' => 'real@example.test']);
        $this->from('/login')->post('/login', ['email' => 'real@example.test', 'password' => 'wrong-wrong'])->assertSessionHasErrors('email');
        $known = session('errors')->first('email');
        $this->from('/login')->post('/login', ['email' => 'nobody@example.test', 'password' => 'wrong-wrong'])->assertSessionHasErrors('email');
        $this->assertSame($known, session('errors')->first('email'));
    }

    public function test_no_http_route_can_trigger_the_scheduler_or_analyses_without_login(): void
    {
        foreach (Route::getRoutes() as $route) {
            $this->assertStringNotContainsString('schedule', $route->uri().$route->getActionName(), 'cron is CLI-only; no web endpoint may run the scheduler');
            $this->assertStringNotContainsString('cron', $route->uri());
        }
    }
}
