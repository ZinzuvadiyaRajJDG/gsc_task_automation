<?php

namespace App\Http\Controllers;

use App\Services\ActivityLogger;
use App\Services\AppSettings;
use App\Services\Gemini\GeminiConnectionTester;
use App\Services\Gsc\GoogleClientFactory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SettingsController extends Controller
{
    public function __construct(private AppSettings $settings, private ActivityLogger $log) {}

    public function general()
    {
        return view('settings.general', [
            'appName' => $this->settings->get('general.app_name', config('app.name')),
            'timezone' => config('app.timezone'),
            'reportingTz' => config('gsc.reporting_timezone'),
            'lag' => config('gsc.min_lag_days'),
            'timezones' => \DateTimeZone::listIdentifiers(),
            'defaultTz' => $this->settings->get('general.timezone', config('app.timezone')),
        ]);
    }

    public function updateGeneral(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'timezone' => ['required', Rule::in(\DateTimeZone::listIdentifiers())],
            'organisation' => ['nullable', 'string', 'max:150'],
        ]);
        $this->settings->set('general.timezone', $data['timezone'], false, $request->user()->id);
        $this->settings->set('general.organisation', $data['organisation'] ?? '', false, $request->user()->id);
        $this->log->log('settings.general_updated', 'success', 'General settings updated', ['timezone' => $data['timezone']]);

        return back()->with('status', 'General settings saved. The scheduling timezone is applied by the automation module (Day 3).');
    }

    public function gsc(GoogleClientFactory $google)
    {
        $sa = $google->serviceAccountCredentials();

        return view('settings.gsc', [
            'serviceAccountEmail' => $sa['client_email'] ?? null,
            'serviceAccountProject' => $sa['project_id'] ?? null,
            'oauthClientId' => $this->settings->get('gsc.oauth_client_id'),
            'oauthSecretSet' => $this->settings->has('gsc.oauth_client_secret'),
            'redirectUri' => route('gsc.oauth.callback'),
        ]);
    }

    public function saveServiceAccount(Request $request): RedirectResponse
    {
        $request->validate(['key_file' => ['nullable', 'file', 'max:64', 'mimetypes:application/json,text/plain'], 'key_json' => ['nullable', 'string', 'max:20000']]);
        $raw = $request->hasFile('key_file') ? file_get_contents($request->file('key_file')->getRealPath()) : (string) $request->input('key_json');
        $data = json_decode($raw, true);

        if (! is_array($data) || ($data['type'] ?? null) !== 'service_account' || empty($data['client_email']) || empty($data['private_key']) || ! str_contains($data['private_key'], 'BEGIN PRIVATE KEY')) {
            return back()->withErrors(['key_json' => 'This is not a valid Google service account JSON key (type, client_email and private_key are required).']);
        }

        $this->settings->set('gsc.service_account', json_encode($data), true, $request->user()->id); // encrypted at rest
        $this->log->log('settings.gsc_service_account_saved', 'success', 'Service account key saved', ['client_email' => $data['client_email']]);

        return back()->with('status', 'Service account saved (encrypted). Add '.$data['client_email'].' as a user on each client property in Search Console.');
    }

    public function removeServiceAccount(Request $request): RedirectResponse
    {
        $this->settings->forget('gsc.service_account');
        $this->log->log('settings.gsc_service_account_removed', 'success', 'Service account key removed');

        return back()->with('status', 'Service account key removed. Clients using it need to be reconnected.');
    }

    public function saveOauth(Request $request): RedirectResponse
    {
        $data = $request->validate(['client_id' => ['required', 'string', 'max:255'], 'client_secret' => [$this->settings->has('gsc.oauth_client_secret') ? 'nullable' : 'required', 'string', 'max:255']]);
        $this->settings->set('gsc.oauth_client_id', $data['client_id'], false, $request->user()->id);
        if (filled($data['client_secret'] ?? null)) {
            $this->settings->set('gsc.oauth_client_secret', $data['client_secret'], true, $request->user()->id);
        }
        $this->log->log('settings.gsc_oauth_saved', 'success', 'Google OAuth client saved');

        return back()->with('status', 'OAuth client saved.');
    }

    public function removeOauth(): RedirectResponse
    {
        $this->settings->forget('gsc.oauth_client_id');
        $this->settings->forget('gsc.oauth_client_secret');
        $this->log->log('settings.gsc_oauth_removed', 'success', 'Google OAuth client removed');

        return back()->with('status', 'OAuth client removed.');
    }

    public function gemini(GeminiConnectionTester $tester, \App\Services\Gemini\GeminiConfig $cfg)
    {
        return view('settings.gemini', [
            'maskedKey' => $this->settings->mask('gemini.api_key') ?? (config('gemini.api_key') ? '••••••••'.substr(config('gemini.api_key'), -4).' (from .env)' : null),
            'model' => $this->settings->get('gemini.model', config('gemini.model')),
            'enabled' => (bool) $this->settings->get('gemini.enabled', config('gemini.enabled')),
            'timeout' => (int) $this->settings->get('gemini.timeout', config('gemini.timeout')),
            'retries' => (int) $this->settings->get('gemini.max_retries', config('gemini.max_retries')),
            'maxTokens' => (int) $this->settings->get('gemini.max_output_tokens', config('gemini.max_output_tokens')),
            'status' => $tester->status(),
            'ack' => $cfg->dataUseAcknowledged(),
            'dailyLimit' => $cfg->dailyLimit(),
            'usedToday' => \App\Models\AiRequestLog::where('purpose', 'task_generation')->where('requested_at', '>=', now()->startOfDay())->count(),
            'lastOk' => \App\Models\AiRequestLog::where('purpose', 'task_generation')->where('status', 'success')->latest('id')->first(),
            'lastFail' => \App\Models\AiRequestLog::where('purpose', 'task_generation')->whereIn('status', ['failed', 'blocked', 'invalid'])->latest('id')->first(),
            'notReady' => $cfg->notReadyReason(),
        ]);
    }

    public function updateGemini(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'api_key' => ['nullable', 'string', 'min:20', 'max:200', 'regex:/^[A-Za-z0-9._\-]+$/'], // AI Studio issues "AIza…" keys and newer "AQ.…" keys (contains a dot)
            'model' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._\-]+$/'],
            'enabled' => ['nullable', 'boolean'],
            'timeout' => ['required', 'integer', 'between:5,300'],
            'max_retries' => ['required', 'integer', 'between:0,5'],
            'max_output_tokens' => ['required', 'integer', 'between:256,65536'],
            'daily_request_limit' => ['nullable', 'integer', 'between:1,10000'],
            'data_use_ack' => ['nullable', 'boolean'],
        ]);
        $uid = $request->user()->id;
        if (filled($data['api_key'] ?? null)) {
            $this->settings->set('gemini.api_key', $data['api_key'], true, $uid); // never echoed back
            $this->settings->forget('gemini.last_test');
        }
        $this->settings->set('gemini.model', $data['model'] ?? '', false, $uid);
        $this->settings->set('gemini.enabled', $request->boolean('enabled') ? '1' : '0', false, $uid);
        $this->settings->set('gemini.timeout', (string) $data['timeout'], false, $uid);
        $this->settings->set('gemini.max_retries', (string) $data['max_retries'], false, $uid);
        $this->settings->set('gemini.max_output_tokens', (string) $data['max_output_tokens'], false, $uid);
        if (filled($data['daily_request_limit'] ?? null)) {
            $this->settings->set('gemini.daily_request_limit', (string) $data['daily_request_limit'], false, $uid);
        }
        $ackBefore = $this->settings->get('gemini.data_use_ack') === '1';
        $this->settings->set('gemini.data_use_ack', $request->boolean('data_use_ack') ? '1' : '0', false, $uid);
        if ($ackBefore !== $request->boolean('data_use_ack')) {
            $this->log->log('gemini.data_use_ack', 'info', $request->boolean('data_use_ack') ? 'Administrator confirmed Gemini data-use terms and quota' : 'Gemini data-use confirmation withdrawn');
        }
        $this->log->log('settings.gemini_updated', 'success', 'Gemini settings updated', ['model' => $data['model'] ?? null, 'key_changed' => filled($data['api_key'] ?? null)]);

        return back()->with('status', 'Gemini settings saved. Use “Test connection” to verify them with a real request.');
    }

    public function testGemini(GeminiConnectionTester $tester): RedirectResponse
    {
        $result = $tester->test();
        $this->log->log('gemini.test', $result['ok'] ? 'success' : 'failure', $result['ok'] ? 'Gemini connection test passed' : 'Gemini connection test failed', ['message' => $result['message']]);

        return back()->with($result['ok'] ? 'status' : 'error', $result['message']);
    }
}
