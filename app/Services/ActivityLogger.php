<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Client;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class ActivityLogger
{
    /** Keys whose values must never reach the log. */
    private const SENSITIVE_CONTAINS = ['password', 'token', 'secret', 'api_key', 'apikey', 'authorization', 'credential', 'private_key'];

    private const SENSITIVE_EXACT = ['key', 'code', 'state'];

    public function log(string $event, string $status = 'info', ?string $description = null, array $context = [], Client|int|null $client = null, ?Model $subject = null, ?int $userId = null): ActivityLog
    {
        return ActivityLog::create([
            'user_id' => $userId ?? Auth::id(),
            'client_id' => $client instanceof Client ? $client->id : $client,
            'event' => $event,
            'status' => $status,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'description' => $description,
            'context' => $context ? $this->sanitize($context) : null,
            'ip_address' => request()?->ip(),
        ]);
    }

    public function sanitize(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            $lk = strtolower((string) $k);
            $sensitive = in_array($lk, self::SENSITIVE_EXACT, true)
                || collect(self::SENSITIVE_CONTAINS)->contains(fn ($s) => str_contains($lk, $s));
            if ($sensitive) {
                $out[$k] = '[redacted]';
            } elseif (is_array($v)) {
                $out[$k] = $this->sanitize($v);
            } elseif (is_string($v)) {
                $out[$k] = mb_substr($v, 0, 500);
            } else {
                $out[$k] = $v;
            }
        }

        return $out;
    }
}
