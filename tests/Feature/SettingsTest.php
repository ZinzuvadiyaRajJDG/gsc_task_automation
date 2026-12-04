<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Services\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    private function saJson(array $o = []): string
    {
        $pem = "-----BEGIN PRIVATE KEY-----
FAKEFAKEFAKEFAKE
-----END PRIVATE KEY-----
"; // not a usable key

        return json_encode($o + ['type' => 'service_account', 'project_id' => 'proj', 'client_email' => 'bot@proj.iam.gserviceaccount.com', 'private_key' => $pem, 'client_id' => '1']);
    }

    public function test_service_account_is_validated_and_stored_encrypted(): void
    {
        $this->actingAs($this->admin());
        $this->put('/settings/gsc/service-account', ['key_json' => $this->saJson()])->assertSessionHas('status');

        $raw = \DB::table('application_settings')->where('key', 'gsc.service_account')->value('value');
        $this->assertStringNotContainsString('PRIVATE KEY', $raw);
        $this->assertStringNotContainsString('bot@proj', $raw);
        $this->assertTrue((bool) \DB::table('application_settings')->where('key', 'gsc.service_account')->value('is_encrypted'));

        $this->get('/settings/gsc')->assertOk()->assertSee('bot@proj.iam.gserviceaccount.com')->assertDontSee('PRIVATE KEY')->assertDontSee('BEGIN');
        $this->assertStringNotContainsString('PRIVATE KEY', json_encode(ActivityLog::all()->toArray()));
    }

    public function test_invalid_service_account_documents_are_rejected(): void
    {
        $this->actingAs($this->admin());
        $this->put('/settings/gsc/service-account', ['key_json' => 'not json'])->assertSessionHasErrors('key_json');
        $this->put('/settings/gsc/service-account', ['key_json' => json_encode(['type' => 'authorized_user'])])->assertSessionHasErrors('key_json');
        $this->put('/settings/gsc/service-account', ['key_json' => $this->saJson(['private_key' => 'nope'])])->assertSessionHasErrors('key_json');
        $this->put('/settings/gsc/service-account', [])->assertSessionHasErrors('key_json');
        $this->assertFalse(app(AppSettings::class)->has('gsc.service_account'));
    }

    public function test_service_account_upload_and_removal(): void
    {
        $this->actingAs($this->admin());
        $this->put('/settings/gsc/service-account', ['key_file' => UploadedFile::fake()->createWithContent('key.json', $this->saJson())])->assertSessionHas('status');
        $this->assertTrue(app(AppSettings::class)->has('gsc.service_account'));
        $this->delete('/settings/gsc/service-account')->assertSessionHas('status');
        $this->assertFalse(app(AppSettings::class)->has('gsc.service_account'));
    }

    public function test_oauth_client_secret_is_encrypted_and_never_rendered(): void
    {
        $this->actingAs($this->admin());
        $this->put('/settings/gsc/oauth', ['client_id' => 'cid', 'client_secret' => 'SUPER-SECRET-VALUE'])->assertSessionHas('status');
        $this->assertStringNotContainsString('SUPER-SECRET', \DB::table('application_settings')->where('key', 'gsc.oauth_client_secret')->value('value'));
        $this->get('/settings/gsc')->assertDontSee('SUPER-SECRET-VALUE')->assertSee('cid');
        $this->put('/settings/gsc/oauth', ['client_id' => 'cid2'])->assertSessionHas('status');
        $this->assertSame('SUPER-SECRET-VALUE', app(AppSettings::class)->get('gsc.oauth_client_secret'));
        $this->put('/settings/gsc/oauth', ['client_id' => ''])->assertSessionHasErrors('client_id');
    }

    public function test_gemini_key_is_encrypted_masked_and_never_leaked(): void
    {
        $this->actingAs($this->admin());
        $key = 'AIzaSyFAKE_TEST_KEY_1234567890abcdef';
        $this->put('/settings/gemini', ['api_key' => $key, 'model' => 'model-x', 'enabled' => 1, 'timeout' => 60, 'max_retries' => 3, 'max_output_tokens' => 4096])->assertSessionHas('status');
        $this->assertStringNotContainsString('AIza', \DB::table('application_settings')->where('key', 'gemini.api_key')->value('value'));
        $this->get('/settings/gemini')->assertOk()->assertDontSee($key)->assertSee('••••••••cdef')->assertSee('model-x');
        $this->assertStringNotContainsString($key, json_encode(ActivityLog::all()->toArray()));

        $this->put('/settings/gemini', ['model' => 'model-y', 'timeout' => 60, 'max_retries' => 3, 'max_output_tokens' => 4096]);
        $this->assertSame($key, app(AppSettings::class)->get('gemini.api_key'));
    }

    public function test_gemini_validation(): void
    {
        $this->actingAs($this->admin());
        $ok = ['timeout' => 60, 'max_retries' => 3, 'max_output_tokens' => 4096];
        $this->put('/settings/gemini', ['timeout' => 1] + $ok)->assertSessionHasErrors('timeout');
        $this->put('/settings/gemini', ['max_retries' => 99] + $ok)->assertSessionHasErrors('max_retries');
        $this->put('/settings/gemini', ['max_output_tokens' => 10] + $ok)->assertSessionHasErrors('max_output_tokens');
        $this->put('/settings/gemini', ['api_key' => 'short'] + $ok)->assertSessionHasErrors('api_key');
        $this->put('/settings/gemini', ['model' => 'bad model; rm -rf'] + $ok)->assertSessionHasErrors('model');
    }

    public function test_new_format_gemini_key_with_a_dot_is_accepted_and_scrubbed_from_provider_errors(): void
    {
        $this->actingAs($this->admin());
        $key = 'AQ.FAKE_TEST_KEY_1234567890abcdefXYZ'; // synthetic; AI Studio now issues "AQ.…" keys as well as "AIza…"
        $this->put('/settings/gemini', ['api_key' => $key, 'model' => 'model-x', 'enabled' => 1, 'timeout' => 60, 'max_retries' => 3, 'max_output_tokens' => 4096])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame($key, app(AppSettings::class)->get('gemini.api_key'));
        $this->get('/settings/gemini')->assertOk()->assertDontSee($key);

        Http::fake(['*' => Http::response(['error' => ['code' => 400, 'message' => "API key not valid: {$key}"]], 400)]);
        $this->post('/settings/gemini/test');
        $stored = (string) app(AppSettings::class)->get('gemini.last_test');
        $this->assertStringNotContainsString($key, $stored);
        $this->assertStringNotContainsString('FAKE_TEST_KEY', $stored);
        $this->get('/settings/gemini')->assertDontSee($key);
    }

    public function test_gemini_test_reports_missing_configuration_and_never_claims_connected(): void
    {
        $this->actingAs($this->admin());
        Http::fake();
        $this->post('/settings/gemini/test')->assertSessionHas('error');
        Http::assertNothingSent();
        $this->get('/settings/gemini')->assertDontSee('>Connected<', false);
    }

    private function resetHttp(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
    }

    public function test_gemini_test_with_double_covers_success_and_failure_modes(): void
    {
        $this->actingAs($this->admin());
        $s = app(AppSettings::class);
        $s->set('gemini.api_key', 'AIzaSyFAKE_TEST_KEY_1234567890abcdef', true);
        $s->set('gemini.model', 'model-x');

        Http::fake(['*' => Http::response(['name' => 'models/model-x', 'supportedGenerationMethods' => ['generateContent']], 200)]);
        $this->post('/settings/gemini/test')->assertSessionHas('status');
        Http::assertSent(fn ($r) => $r->hasHeader('x-goog-api-key') && ! str_contains($r->url(), 'AIza'));
        $this->get('/settings/gemini')->assertSee('>Connected<', false);

        $this->resetHttp();
        Http::fake(['*' => Http::response(['error' => ['message' => 'API key not valid']], 400)]);
        $this->post('/settings/gemini/test')->assertSessionHas('error');
        $this->get('/settings/gemini')->assertDontSee('>Connected<', false)->assertSee('Test failed');

        $this->resetHttp();
        Http::fake(['*' => Http::response(['error' => ['message' => 'not found']], 404)]);
        $this->post('/settings/gemini/test')->assertSessionHas('error', fn ($m) => str_contains($m, 'not found'));

        $this->resetHttp();
        Http::fake(['*' => Http::response(['error' => ['message' => 'quota']], 429)]);
        $this->post('/settings/gemini/test')->assertSessionHas('error', fn ($m) => str_contains($m, 'Quota'));

        $this->resetHttp();
        Http::fake(['*' => Http::response(['supportedGenerationMethods' => ['embedContent']], 200)]);
        $this->post('/settings/gemini/test')->assertSessionHas('error', fn ($m) => str_contains($m, 'generateContent'));

        $this->resetHttp();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout key=AIzaSECRET'));
        $this->post('/settings/gemini/test')->assertSessionHas('error', fn ($m) => ! str_contains($m, 'AIzaSECRET'));
    }

    public function test_general_settings_validate_timezone(): void
    {
        $this->actingAs($this->admin());
        $this->put('/settings/general', ['timezone' => 'Mars/Olympus'])->assertSessionHasErrors('timezone');
        $this->put('/settings/general', ['timezone' => 'Asia/Kolkata', 'organisation' => 'Acme'])->assertSessionHas('status');
        $this->assertSame('Asia/Kolkata', app(AppSettings::class)->get('general.timezone'));
    }

    public function test_app_settings_encryption_roundtrip_and_tamper_safety(): void
    {
        $s = app(AppSettings::class);
        $s->set('x.secret', 'hello', true);
        $this->assertSame('hello', $s->get('x.secret'));
        \DB::table('application_settings')->where('key', 'x.secret')->update(['value' => 'garbage']);
        $this->assertSame('fallback', (new AppSettings)->get('x.secret', 'fallback'));
        $s->set('y', 'hello', true);
        $this->assertSame('••••••••ello', $s->mask('y'));
    }
}
