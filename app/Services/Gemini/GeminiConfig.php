<?php

namespace App\Services\Gemini;

use App\Services\AppSettings;

/** Single place that resolves effective Gemini settings (admin UI values override .env). */
class GeminiConfig
{
    public function __construct(private AppSettings $settings) {}

    public function apiKey(): ?string
    {
        return $this->settings->get('gemini.api_key') ?: config('gemini.api_key') ?: null;
    }

    public function model(): ?string
    {
        return $this->settings->get('gemini.model') ?: config('gemini.model') ?: null;
    }

    public function enabled(): bool
    {
        return (bool) $this->settings->get('gemini.enabled', config('gemini.enabled'));
    }

    public function timeout(): int
    {
        return (int) $this->settings->get('gemini.timeout', config('gemini.timeout'));
    }

    public function maxRetries(): int
    {
        return (int) $this->settings->get('gemini.max_retries', config('gemini.max_retries'));
    }

    public function maxOutputTokens(): int
    {
        return (int) $this->settings->get('gemini.max_output_tokens', config('gemini.max_output_tokens'));
    }

    public function dailyLimit(): int
    {
        return (int) $this->settings->get('gemini.daily_request_limit', config('gemini.daily_request_limit'));
    }

    /**
     * An administrator must confirm they checked free-tier availability, data-use terms and quotas before any
     * client data is sent. Without it the application never calls Gemini for task generation.
     */
    public function dataUseAcknowledged(): bool
    {
        return $this->settings->get('gemini.data_use_ack') === '1';
    }

    /** Null when ready to generate, otherwise a short reason suitable for the UI. */
    public function notReadyReason(): ?string
    {
        return match (true) {
            ! $this->enabled() => 'Gemini task generation is disabled in settings.',
            ! $this->apiKey() => 'No Gemini API key is configured.',
            ! $this->model() => 'No Gemini model ID is configured.',
            ! $this->dataUseAcknowledged() => 'An administrator has not yet confirmed Gemini data-use terms, quotas and tier (Settings → Google Gemini).',
            default => null,
        };
    }
}
