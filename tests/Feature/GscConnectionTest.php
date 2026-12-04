<?php

namespace Tests\Feature;

use App\Exceptions\GscException;
use App\Models\GscConnection;
use App\Services\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GscConnectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_lists_properties_and_connects_with_a_live_verification(): void
    {
        $fake = $this->fakeGsc();
        $client = $this->client();
        $this->actingAs($this->admin());

        $this->get("/clients/{$client->id}/gsc/properties?method=service_account")->assertOk()->assertSee('sc-domain:fixture.test')->assertSee('https://www.fixture.test/');
        $this->post("/clients/{$client->id}/gsc/property", ['method' => 'service_account', 'property' => 'https://www.fixture.test/'])->assertRedirect("/clients/{$client->id}");

        $conn = $client->fresh()->gscConnection;
        $this->assertSame('connected', $conn->status);
        $this->assertSame('https://www.fixture.test/', $conn->property_identifier);
        $this->assertSame('https://www.fixture.test/', $client->fresh()->gsc_property);
        $this->assertSame('siteFullUser', $conn->permission_level);
        $this->assertTrue($conn->last_test_ok);
        $this->assertNotEmpty($fake->callsFor(''), 'a real Search Analytics request was issued to verify access');
        $this->assertDatabaseHas('activity_logs', ['event' => 'gsc.connected', 'client_id' => $client->id]);
    }

    public function test_property_not_reported_by_google_is_rejected_even_if_posted(): void
    {
        $this->fakeGsc();
        $client = $this->client();
        $this->actingAs($this->admin());
        $this->post("/clients/{$client->id}/gsc/property", ['method' => 'service_account', 'property' => 'https://evil.example/'])->assertSessionHas('error');
        $this->assertNull($client->fresh()->gscConnection);
        $this->assertNull($client->fresh()->gsc_property);
    }

    public function test_unverified_permission_is_not_usable(): void
    {
        $this->fakeGsc();
        $client = $this->client();
        $this->actingAs($this->admin());
        $this->post("/clients/{$client->id}/gsc/property", ['method' => 'service_account', 'property' => 'https://unverified.test/'])->assertSessionHas('error');
        $this->assertNull($client->fresh()->gsc_property);
    }

    public function test_listing_failure_is_shown_not_swallowed(): void
    {
        $fake = $this->fakeGsc();
        $fake->listException = new GscException('Permission denied for this property (403).', 'permission', 403);
        $client = $this->client();
        $this->actingAs($this->admin())->get("/clients/{$client->id}/gsc/properties")->assertOk()->assertSee('Could not load properties')->assertSee('Permission denied');
    }

    public function test_connection_test_passes_and_fails_with_recorded_state(): void
    {
        $fake = $this->fakeGsc();
        $client = $this->connectedClient();
        $this->actingAs($this->admin());
        $this->post("/clients/{$client->id}/gsc/test")->assertSessionHas('status');
        $this->assertTrue($client->gscConnection->fresh()->last_test_ok);

        $fake->sites = []; // property vanished from the account
        $this->post("/clients/{$client->id}/gsc/test")->assertSessionHas('error');
        $c = $client->gscConnection->fresh();
        $this->assertFalse($c->last_test_ok);
        $this->assertSame('error', $c->status);
        $this->assertNotEmpty($c->last_error);
    }

    public function test_revoked_credentials_are_surfaced_as_revoked(): void
    {
        $fake = $this->fakeGsc();
        $fake->listException = new GscException('Google authorization failed: invalid_grant', 'auth');
        $client = $this->connectedClient();
        $this->actingAs($this->admin())->post("/clients/{$client->id}/gsc/test")->assertSessionHas('error');
        $this->assertSame('revoked', $client->gscConnection->fresh()->status);
        $this->get("/clients/{$client->id}")->assertSee('Access revoked');
    }

    public function test_disconnect_wipes_credentials_but_preserves_history(): void
    {
        $this->fakeGsc();
        $client = $this->connectedClient();
        $client->gscConnection->update(['auth_type' => 'oauth', 'refresh_token' => 'secret-refresh', 'access_token' => 'secret-access']);
        $run = \App\Models\GscFetchRun::create(['client_id' => $client->id, 'property_identifier' => 'x', 'search_type' => 'web', 'current_start' => '2026-11-23', 'current_end' => '2026-11-29', 'previous_start' => '2026-11-16', 'previous_end' => '2026-11-22', 'status' => 'completed']);

        $this->actingAs($this->admin())->delete("/clients/{$client->id}/gsc")->assertRedirect();
        $c = $client->gscConnection->fresh();
        $this->assertSame('not_connected', $c->status);
        $this->assertNull($c->refresh_token);
        $this->assertNull($c->access_token);
        $this->assertNull($client->fresh()->gsc_property);
        $this->assertNotNull($run->fresh());
    }

    public function test_oauth_tokens_are_encrypted_at_rest_and_hidden_from_serialisation(): void
    {
        $client = $this->connectedClient();
        $client->gscConnection->update(['auth_type' => 'oauth', 'refresh_token' => 'REFRESH-SECRET-123']);
        $raw = \DB::table('gsc_connections')->where('client_id', $client->id)->value('refresh_token');
        $this->assertStringNotContainsString('REFRESH-SECRET-123', $raw);
        $this->assertSame('REFRESH-SECRET-123', $client->gscConnection->fresh()->refresh_token);
        $this->assertStringNotContainsString('REFRESH-SECRET', json_encode($client->gscConnection->fresh()->toArray()));
    }

    public function test_oauth_callback_rejects_missing_or_mismatched_state(): void
    {
        $client = $this->client();
        $this->actingAs($this->admin());
        $this->get('/gsc/oauth/callback?code=abc&state=nope')->assertForbidden();
        $this->withSession(['gsc_oauth' => ['state' => 'expected', 'client_id' => $client->id]])->get('/gsc/oauth/callback?code=abc&state=forged')->assertForbidden();
        $this->assertNull($client->fresh()->gscConnection);
    }

    public function test_oauth_denial_is_handled_without_creating_a_connection(): void
    {
        $client = $this->client();
        $this->actingAs($this->admin())->withSession(['gsc_oauth' => ['state' => 's', 'client_id' => $client->id]])
            ->get('/gsc/oauth/callback?error=access_denied&state=s')->assertRedirect("/clients/{$client->id}")->assertSessionHas('error');
        $this->assertNull($client->fresh()->gscConnection);
    }

    public function test_oauth_redirect_requires_configuration_and_requests_read_only_offline_access(): void
    {
        $client = $this->client();
        $this->actingAs($this->admin());
        $this->get("/clients/{$client->id}/gsc/oauth")->assertSessionHas('error');

        $s = app(AppSettings::class);
        $s->set('gsc.oauth_client_id', 'cid.apps.googleusercontent.com');
        $s->set('gsc.oauth_client_secret', 'csecret', true);
        $res = $this->get("/clients/{$client->id}/gsc/oauth");
        $loc = $res->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/', $loc);
        parse_str(parse_url($loc, PHP_URL_QUERY), $q);
        $this->assertSame('https://www.googleapis.com/auth/webmasters.readonly', $q['scope']);
        $this->assertSame('offline', $q['access_type']);
        $this->assertSame(session('gsc_oauth.state'), $q['state']);
        $this->assertStringNotContainsString('csecret', $loc);
    }

    public function test_members_cannot_connect_test_or_disconnect(): void
    {
        $this->fakeGsc();
        $m = $this->member();
        $client = $this->connectedClient();
        $client->users()->attach($m);
        $this->actingAs($m);
        $this->get("/clients/{$client->id}/gsc/properties")->assertForbidden();
        $this->post("/clients/{$client->id}/gsc/test")->assertForbidden();
        $this->delete("/clients/{$client->id}/gsc")->assertForbidden();
        $this->post("/clients/{$client->id}/gsc/property", ['method' => 'service_account', 'property' => 'sc-domain:fixture.test'])->assertForbidden();
        $this->assertSame('connected', $client->gscConnection->fresh()->status);
    }
}
