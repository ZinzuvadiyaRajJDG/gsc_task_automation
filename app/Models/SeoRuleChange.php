<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeoRuleChange extends Model
{
    protected $table = 'seo_rule_changes';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'old_value' => 'array',
            'new_value' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
