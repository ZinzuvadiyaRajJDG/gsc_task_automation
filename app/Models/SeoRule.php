<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeoRule extends Model
{
    protected $table = 'seo_rules';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'value' => 'array',
        ];
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }
}
