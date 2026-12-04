<?php

namespace App\Models;

use App\Models\Concerns\ClientScoped;
use Illuminate\Database\Eloquent\Model;

class SeoOpportunity extends Model
{
    use ClientScoped;

    protected $table = 'seo_opportunities';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'current_metrics' => 'array',
            'previous_metrics' => 'array',
            'changes' => 'array',
            'evidence' => 'array',
            'priority_score' => 'float',
            'current_start' => 'date',
            'current_end' => 'date',
            'previous_start' => 'date',
            'previous_end' => 'date',
        ];
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function analysisRun()
    {
        return $this->belongsTo(AnalysisRun::class);
    }
}
