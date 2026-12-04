<?php

namespace App\Models;

use App\Models\Concerns\ClientScoped;
use Illuminate\Database\Eloquent\Model;

class TimeTracking extends Model
{
    use ClientScoped;

    protected $table = 'time_tracking';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'manual_review_minutes' => 'float',
            'ai_assisted_review_minutes' => 'float',
            'human_review_minutes' => 'float',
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
