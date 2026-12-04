<?php

return [
    // Google Gemini Developer API (Google AI Studio key). No other AI provider is supported.
    'api_key' => env('GEMINI_API_KEY'),
    // Intentionally no default: the exact model ID must be verified and configured by an administrator.
    'model' => env('GEMINI_MODEL'),
    'enabled' => (bool) env('GEMINI_ENABLED', true),
    'timeout' => (int) env('GEMINI_TIMEOUT', 60),
    'max_retries' => (int) env('GEMINI_MAX_RETRIES', 3),
    'max_output_tokens' => (int) env('GEMINI_MAX_OUTPUT_TOKENS', 4096),
    // Budget guard: maximum task-generation requests per calendar day (application timezone).
    'daily_request_limit' => (int) env('GEMINI_DAILY_REQUEST_LIMIT', 60),
    // Backoff (ms) between bounded retries of transient failures (timeouts, 5xx, 429).
    'retry_backoff_ms' => [1500, 4000, 8000, 15000, 30000],
    'base_url' => 'https://generativelanguage.googleapis.com/v1beta',
];
