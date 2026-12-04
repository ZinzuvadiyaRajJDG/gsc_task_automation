<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaskReview extends Model
{
    protected $table = 'task_reviews';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'original_content' => 'array',
            'modified_content' => 'array',
            'decided_at' => 'datetime',
        ];
    }

    public function task()
    {
        return $this->belongsTo(SeoTask::class, 'seo_task_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
