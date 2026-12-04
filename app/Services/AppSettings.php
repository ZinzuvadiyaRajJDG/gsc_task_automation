<?php

namespace App\Services;

use App\Models\ApplicationSetting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;

/**
 * Key/value application settings. Secrets are stored encrypted with the app key and are never
 * returned to views or logs - callers only get a masked hint via mask().
 */
class AppSettings
{
    /** @var array<string,ApplicationSetting|null> */
    private array $cache = [];

    public function get(string $key, mixed $default = null): mixed
    {
        $row = $this->row($key);
        if (! $row || $row->value === null) {
            return $default;
        }
        if ($row->is_encrypted) {
            try {
                return Crypt::decryptString($row->value);
            } catch (DecryptException) {
                return $default;
            }
        }

        return $row->value;
    }

    public function set(string $key, mixed $value, bool $encrypt = false, ?int $userId = null): void
    {
        $stored = $value === null ? null : ($encrypt ? Crypt::encryptString((string) $value) : (string) $value);
        ApplicationSetting::updateOrCreate(
            ['key' => $key],
            ['value' => $stored, 'is_encrypted' => $encrypt, 'updated_by' => $userId],
        );
        unset($this->cache[$key]);
    }

    public function forget(string $key): void
    {
        ApplicationSetting::where('key', $key)->delete();
        unset($this->cache[$key]);
    }

    public function has(string $key): bool
    {
        return filled($this->get($key));
    }

    /** "••••abcd" style hint; never the real secret. */
    public function mask(string $key): ?string
    {
        $v = $this->get($key);

        return filled($v) ? '••••••••'.substr((string) $v, -4) : null;
    }

    private function row(string $key): ?ApplicationSetting
    {
        if (! array_key_exists($key, $this->cache)) {
            $this->cache[$key] = Schema::hasTable('application_settings')
                ? ApplicationSetting::where('key', $key)->first()
                : null;
        }

        return $this->cache[$key];
    }
}
