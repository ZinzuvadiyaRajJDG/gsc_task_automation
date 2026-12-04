<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaskActivityLog extends Model
{
    protected $table = 'task_activity_logs';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function task()
    {
        return $this->belongsTo(SeoTask::class, 'seo_task_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
