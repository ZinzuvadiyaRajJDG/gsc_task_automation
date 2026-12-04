<?php

namespace App\Models;

use App\Services\Gsc\ComparisonPeriods;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One scheduled analysis for one client and one intended pair of date windows (unique: the idempotency anchor). */
class AutomationCycle extends Model
{
    protected $guarded = [];

    public const STATUS_LABELS = [
        'pending' => 'Queued', 'running' => 'Running', 'waiting_for_data' => 'Waiting for data', 'retry_wait' => 'Retry scheduled',
        'completed' => 'Completed', 'partial' => 'Partially completed', 'failed' => 'Failed', 'skipped' => 'Skipped',
    ];

    protected function casts(): array
    {
        return [
            'current_start' => 'date', 'current_end' => 'date', 'previous_start' => 'date', 'previous_end' => 'date',
            'slot_at' => 'datetime', 'next_attempt_at' => 'datetime', 'last_attempt_at' => 'datetime', 'finished_at' => 'datetime',
            'permanent' => 'boolean',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function analysisRun(): BelongsTo
    {
        return $this->belongsTo(AnalysisRun::class);
    }

    public function periods(): ComparisonPeriods
    {
        return new ComparisonPeriods($this->current_start->toDateString(), $this->current_end->toDateString(), $this->previous_start->toDateString(), $this->previous_end->toDateString());
    }

    public function label(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['pending', 'running', 'waiting_for_data', 'retry_wait'], true);
    }
}
