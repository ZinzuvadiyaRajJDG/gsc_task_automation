<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GscFetchRun extends Model
{
    protected $table = 'gsc_fetch_runs';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'request_config' => 'array',
            'completeness' => 'array',
            'data_gaps' => 'array',
            'stats' => 'array',
            'current_start' => 'date',
            'current_end' => 'date',
            'previous_start' => 'date',
            'previous_end' => 'date',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_PARTIAL = 'partial';
    public const STATUS_FAILED = 'failed';

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function pageRows()
    {
        return $this->hasMany(GscPageData::class);
    }

    public function queryRows()
    {
        return $this->hasMany(GscQueryData::class);
    }

    public function propertyRows()
    {
        return $this->hasMany(GscPropertyData::class);
    }

    public function hasUsableData(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_PARTIAL], true);
    }
}
