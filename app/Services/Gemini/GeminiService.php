<?php

namespace App\Services\Gemini;

use App\Exceptions\GeminiException;
use App\Models\AiRequestLog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin, safe wrapper around the Gemini Developer API (REST, v1beta generateContent) via Laravel's HTTP client.
 *  - API key only in the x-goog-api-key header; never in URLs, logs, exceptions or responses.
 *  - Bounded retries (timeouts, 5xx, 429) with backoff; auth/model/bad-request failures are not retried.
 *  - Every call writes one ai_request_logs row (no prompt text, no credentials).
 *  - Daily request budget and the "data-use acknowledged" gate are enforced before any network call.
 */
class GeminiService
{
    public function __construct(private GeminiConfig $config) {}

    /**
     * @param  array<string,mixed>  $body  generateContent request body
     * @param  array{client_id?:int,analysis_run_id?:int,seo_opportunity_id?:int,request_hash?:string}  $ctx
     * @return array{text:string,finish_reason:?string,usage:array{input:?int,output:?int},log:AiRequestLog,retries:int,duration_ms:int}
     *
     * @throws GeminiException
     */
    public function generate(array $body, array $ctx = []): array
    {
        if ($reason = $this->config->notReadyReason()) {
            throw new GeminiException($reason, 'not_ready');
        }
        if ($this->config->dailyLimit() > 0 && $this->usedToday() >= $this->config->dailyLimit()) {
            throw new GeminiException('The daily Gemini request budget ('.$this->config->dailyLimit().') has been reached. Increase it in Settings or retry tomorrow.', 'limit');
        }

        $model = $this->config->model();
        $key = $this->config->apiKey();
        $url = rtrim(config('gemini.base_url'), '/').'/models/'.rawurlencode($model).':generateContent';
        $log = AiRequestLog::create([
            'provider' => 'gemini', 'model' => $model, 'purpose' => 'task_generation', 'status' => 'pending',
            'client_id' => $ctx['client_id'] ?? null, 'analysis_run_id' => $ctx['analysis_run_id'] ?? null,
            'seo_opportunity_id' => $ctx['seo_opportunity_id'] ?? null, 'request_hash' => $ctx['request_hash'] ?? null, 'requested_at' => now(),
        ]);
        $t0 = microtime(true);
        $attempt = 0;

        try {
            while (true) {
                try {
                    $res = Http::timeout($this->config->timeout())->withHeaders(['x-goog-api-key' => $key])->acceptJson()->asJson()->post($url, $body);
                    $parsed = $this->interpret($res, $key);
                    $ms = (int) round((microtime(true) - $t0) * 1000);
                    $log->update(['status' => 'success', 'retry_count' => $attempt, 'input_tokens' => $parsed['usage']['input'], 'output_tokens' => $parsed['usage']['output'], 'duration_ms' => $ms, 'responded_at' => now()]);

                    return $parsed + ['log' => $log->fresh(), 'retries' => $attempt, 'duration_ms' => $ms];
                } catch (ConnectionException $e) {
                    $ex = new GeminiException('Could not reach the Gemini API (timeout or network): '.$this->scrub($e->getMessage(), $key), 'timeout');
                } catch (GeminiException $e) {
                    $ex = $e;
                }

                if (! $ex->isTransient() || $ex->kind === 'incomplete' || $ex->kind === 'empty' || $attempt >= $this->config->maxRetries()) {
                    throw $ex;
                }
                if ($ex->retryAfter !== null && $ex->retryAfter > 60) {
                    throw $ex; // the provider asked for a longer pause than a web/cron request should hold: the scheduler retries later
                }
                $backoff = max(config('gemini.retry_backoff_ms')[$attempt] ?? 30000, ($ex->retryAfter ?? 0) * 1000);
                if ($backoff > 0) {
                    usleep(min($backoff, 60000) * 1000);
                }
                $attempt++;
            }
        } catch (GeminiException $e) {
            $log->update([
                'status' => in_array($e->kind, ['blocked'], true) ? 'blocked' : 'failed', 'generation_status' => $e->kind, 'retry_count' => $attempt,
                'duration_ms' => (int) round((microtime(true) - $t0) * 1000), 'error_message' => mb_substr($e->getMessage(), 0, 500), 'responded_at' => now(),
            ]);
            throw $e;
        }
    }

    public function usedToday(): int
    {
        return AiRequestLog::where('purpose', 'task_generation')->where('requested_at', '>=', now()->startOfDay())->count();
    }

    /** The provider's own retry guidance: the Retry-After header, or Gemini's error.details[].retryDelay ("37s"). */
    private function retryAfterSeconds(Response $res): ?int
    {
        $h = $res->header('Retry-After');
        if ($h !== null && $h !== '' && ctype_digit((string) $h)) {
            return (int) $h;
        }
        foreach ((array) $res->json('error.details', []) as $d) {
            if (is_array($d) && isset($d['retryDelay']) && preg_match('/^(\d+(?:\.\d+)?)s$/', (string) $d['retryDelay'], $m)) {
                return (int) ceil((float) $m[1]);
            }
        }

        return null;
    }

    /** Turn an HTTP response into text + usage, or throw a classified, scrubbed exception. */
    private function interpret(Response $res, ?string $key): array
    {
        $status = $res->status();
        if (! $res->successful()) {
            $msg = $this->scrub((string) ($res->json('error.message') ?? 'HTTP '.$status), $key);
            $kind = match (true) {
                $status === 404 => 'model',
                $status === 429 => 'quota',
                in_array($status, [401, 403], true) => 'auth',
                $status === 400 => stripos($msg, 'api key') !== false ? 'auth' : 'invalid',
                $status >= 500 => 'server',
                default => 'server',
            };

            $retryAfter = $this->retryAfterSeconds($res);

            throw new GeminiException(match ($kind) {
                'model' => 'The configured Gemini model was not found or is no longer available. Choose a current model ID. '.$msg,
                'quota' => 'Gemini quota or rate limit reached. '.$msg,
                'auth' => 'Gemini rejected the API key or the project has no access. '.$msg,
                'invalid' => 'Gemini rejected the request (check model structured-output support). '.$msg,
                default => 'Gemini service error. '.$msg,
            }, $kind, $status, [], $retryAfter);
        }

        $block = $res->json('promptFeedback.blockReason');
        if ($block) {
            throw new GeminiException("Gemini blocked the request ({$block}).", 'blocked', $status);
        }
        $cand = $res->json('candidates.0');
        if (! is_array($cand)) {
            throw new GeminiException('Gemini returned no candidates (empty or filtered response).', 'empty', $status);
        }
        $finish = $cand['finishReason'] ?? null;
        if (in_array($finish, ['SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'RECITATION', 'SPII'], true)) {
            throw new GeminiException("Gemini withheld the answer ({$finish}).", 'blocked', $status);
        }
        if ($finish === 'MAX_TOKENS') {
            throw new GeminiException('Gemini stopped at the output token limit, so the response is incomplete. Raise the maximum output tokens.', 'incomplete', $status);
        }
        $text = '';
        foreach ((array) data_get($cand, 'content.parts', []) as $part) {
            if (is_array($part) && isset($part['text']) && empty($part['thought'])) {
                $text .= $part['text'];
            }
        }
        if (trim($text) === '') {
            throw new GeminiException('Gemini returned an empty response.', 'empty', $status);
        }

        return [
            'text' => $text,
            'finish_reason' => $finish,
            'usage' => ['input' => $res->json('usageMetadata.promptTokenCount'), 'output' => $res->json('usageMetadata.candidatesTokenCount')],
        ];
    }

    /** Remove anything that looks like a credential before a message is stored or shown. */
    private function scrub(string $text, ?string $key): string
    {
        if ($key) {
            $text = str_replace($key, '[redacted]', $text);
        }
        $text = preg_replace('/(AIza[0-9A-Za-z_\-]{20,}|AQ\.[0-9A-Za-z._\-]{20,})/', '[redacted]', $text);
        $text = preg_replace('/(key=)[^&\s]+/i', '$1[redacted]', $text);

        return mb_substr($text, 0, 300);
    }
}
