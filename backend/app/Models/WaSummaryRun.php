<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WaSummaryRun extends Model
{
    protected $fillable = [
        'summary_date',
        'group_id',
        'status',
        'trigger',
        'summary',
        'conversation_summary',
        'order_summary',
        'topics',
        'ai_provider',
        'ai_model',
        'prompt_version',
        'message_count',
        'token_usage',
        'redaction_map',
        'error',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'summary_date' => 'date',
        'topics' => 'array',
        'token_usage' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function candidates(): HasMany
    {
        return $this->hasMany(WaOrderCandidate::class, 'summary_run_id');
    }
}
