<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GscPropertyData extends Model
{
    protected $table = 'gsc_property_data';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'fetched_at' => 'datetime',
            'ctr' => 'float',
            'position' => 'float',
            'data_date' => 'date',
            'is_incomplete' => 'boolean',
        ];
    }

    public function fetchRun()
    {
        return $this->belongsTo(GscFetchRun::class, 'gsc_fetch_run_id');
    }
}
