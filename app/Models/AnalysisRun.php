<?php

namespace App\Models;

use App\Models\Concerns\ClientScoped;
use Illuminate\Database\Eloquent\Model;

class AnalysisRun extends Model
{
    use ClientScoped;

    protected $table = 'analysis_runs';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'current_start' => 'date',
            'current_end' => 'date',
            'previous_start' => 'date',
            'previous_end' => 'date',
            'rules_snapshot' => 'array',
            'summary' => 'array',
            'options' => 'array',
            'heartbeat_at' => 'datetime',
            'data_gaps' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function opportunities()
    {
        return $this->hasMany(SeoOpportunity::class);
    }

    public function tasks()
    {
        return $this->hasMany(SeoTask::class);
    }
}
