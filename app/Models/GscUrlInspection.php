<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GscUrlInspection extends Model
{
    protected $table = 'gsc_url_inspections';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'rich_items' => 'array',
            'last_crawl_at' => 'datetime',
            'inspected_at' => 'datetime',
        ];
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }
}
