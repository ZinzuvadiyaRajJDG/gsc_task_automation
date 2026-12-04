<?php

namespace App\Models;

use App\Models\Concerns\ClientScoped;
use Illuminate\Database\Eloquent\Model;

class SeoTask extends Model
{
    use ClientScoped;

    protected $table = 'seo_tasks';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'metrics' => 'array',
            'proposed_actions' => 'array',
            'original_ai_content' => 'array',
            'current_start' => 'date',
            'current_end' => 'date',
            'previous_start' => 'date',
            'previous_end' => 'date',
            'generated_at' => 'datetime',
            'approved_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function opportunity()
    {
        return $this->belongsTo(SeoOpportunity::class, 'seo_opportunity_id');
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function reviews()
    {
        return $this->hasMany(TaskReview::class);
    }

    public function activity()
    {
        return $this->hasMany(TaskActivityLog::class);
    }
}
