<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WaMonitoredGroup extends Model
{
    protected $fillable = ['group_id', 'name', 'is_active', 'product_ids', 'last_seen_at'];

    protected $casts = [
        'is_active' => 'boolean',
        'product_ids' => 'array',
        'last_seen_at' => 'datetime',
    ];
}
