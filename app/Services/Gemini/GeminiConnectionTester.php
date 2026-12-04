<?php

namespace App\Services\Gemini;

use App\Services\AppSettings;
use Illuminate\Support\Facades\Http;

/**
 * Day 1 scope: secure configuration + a REAL connection test against the Gemini Developer API
 * (Google AI Studio key). "Connected" is only ever shown after a real successful request.
 * Task generation (GeminiService etc.) is built on Day 2.
 */
class GeminiConnectionTester
{
    public function __construct(private AppSettings $settings) {}

    public function apiKey(): ?string
    {
        return $this->settings->get('gemini.api_key') ?: config('gemini.api_key');
    }

    public function model(): ?string
    {
        return $this->settings->get('gemini.model') ?: config('gemini.model');
    }

    /** @return array{ok:bool,message:string} */
    public function test(): array
    {
        $key = $this->apiKey();
        $model = $this->model();
        if (! $key) {
            return $this->record(false, 'No API key configured. Create one in Google AI Studio and save it here.');
        }
        if (! $model) {
            return $this->record(false, 'No model ID configured. Choose an available Gemini Flash model ID from the AI Studio model list.');
        }

        $timeout = (int) $this->settings->get('gemini.timeout', config('gemini.timeout'));
        $url = rtrim(config('gemini.base_url'), '/').'/models/'.rawurlencode($model);

        try {
            // Lightweight, free metadata call: verifies the key AND that the model ID exists for this project.
            $res = Http::timeout($timeout)->withHeaders(['x-goog-api-key' => $key])->acceptJson()->get($url);
        } catch (\Throwable $e) {
            return $this->record(false, 'Could not reach the Gemini API: '.mb_substr(preg_replace('/key=[^&\s]+/', 'key=[redacted]', $e->getMessage()), 0, 200));
        }

        if ($res->successful()) {
            $methods = $res->json('supportedGenerationMethods', []);
            if (! in_array('generateContent', $methods, true)) {
                return $this->record(false, "Model {$model} does not support generateContent.");
            }

            return $this->record(true, "Connected. Model {$model} is available for this API key.");
        }

        $msg = $res->json('error.message') ?? 'HTTP '.$res->status();

        return $this->record(false, match ($res->status()) {
            400, 403 => 'The API key was rejected: '.mb_substr($msg, 0, 160),
            404 => "Model {$model} was not found for this key. Pick a currently available model ID.",
            429 => 'Quota or rate limit reached: '.mb_substr($msg, 0, 160),
            default => 'Gemini API error: '.mb_substr($msg, 0, 160),
        });
    }

    /** @return array{ok:?bool,message:?string,at:?string} */
    public function status(): array
    {
        $raw = $this->settings->get('gemini.last_test');
        $d = $raw ? json_decode($raw, true) : null;

        return ['ok' => $d['ok'] ?? null, 'message' => $d['message'] ?? null, 'at' => $d['at'] ?? null];
    }

    private function record(bool $ok, string $message): array
    {
        // Provider error text can echo the key: remove the exact configured key and anything shaped like one before storing/showing.
        if ($key = $this->apiKey()) {
            $message = str_replace($key, '[redacted]', $message);
        }
        $message = preg_replace(['/(AIza[0-9A-Za-z_\-]{20,}|AQ\.[0-9A-Za-z._\-]{20,})/', '/(key=)[^&\s]+/i'], ['[redacted]', '$1[redacted]'], $message);

        $this->settings->set('gemini.last_test', json_encode(['ok' => $ok, 'message' => $message, 'at' => now()->toIso8601String()]));

        return ['ok' => $ok, 'message' => $message];
    }
}
