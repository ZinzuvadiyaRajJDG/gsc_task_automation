<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Client extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_INACTIVE = 'inactive';

    protected $fillable = ['name', 'website_url', 'website_host', 'gsc_property', 'status', 'automation_enabled', 'notes', 'created_by'];

    protected function casts(): array
    {
        return [
            'automation_enabled' => 'boolean',
            'last_data_fetch_at' => 'datetime',
            'last_analysis_at' => 'datetime',
        ];
    }

    /** Normalised host used for duplicate detection: lower-case, no scheme, no "www.", no path. */
    public static function normalizeHost(string $url): string
    {
        $url = trim($url);
        if (! preg_match('#^https?://#i', $url)) {
            $url = 'https://'.$url;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return preg_replace('/^www\./', '', $host);
    }

    public function gscConnection(): HasOne
    {
        return $this->hasOne(GscConnection::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    public function fetchRuns(): HasMany
    {
        return $this->hasMany(GscFetchRun::class);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('status', self::STATUS_ACTIVE);
    }

    /** Data isolation: restrict a client query to what the user may access. */
    public function scopeAccessibleBy(Builder $q, User $user): Builder
    {
        if ($user->isAdmin()) {
            return $q;
        }

        return $q->whereIn('clients.id', $user->clients()->select('clients.id'));
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function gscStatus(): string
    {
        return $this->gscConnection?->status ?? GscConnection::STATUS_NOT_CONNECTED;
    }
}
