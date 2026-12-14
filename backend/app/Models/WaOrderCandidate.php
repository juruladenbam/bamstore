<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WaOrderCandidate extends Model
{
    public const STATUSES = [
        'needs_review' => 'Perlu Review',
        'draft' => 'Draft',
        'approved' => 'Disetujui',
        'rejected' => 'Ditolak',
        'duplicate' => 'Duplikat',
        'imported' => 'Sudah Diimport',
        'superseded' => 'Digantikan',
    ];

    protected $fillable = [
        'summary_run_id',
        'group_id',
        'group_name',
        'candidate_date',
        'checkout_name',
        'phone_number',
        'qobilah',
        'payment_method',
        'format_source',
        'confidence',
        'status',
        'notes',
        'excerpt',
        'source_message_ids',
        'ai_notes',
        'raw_ai_json',
        'duplicate_flag',
        'duplicate_reason',
        'duplicate_of_candidate_id',
        'duplicate_of_order_id',
        'reviewed_by',
        'reviewed_at',
        'imported_order_id',
        'import_error',
        'rolled_back_at',
    ];

    protected $casts = [
        'candidate_date' => 'date',
        'confidence' => 'decimal:2',
        'source_message_ids' => 'array',
        'duplicate_flag' => 'boolean',
        'reviewed_at' => 'datetime',
        'rolled_back_at' => 'datetime',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(WaSummaryRun::class, 'summary_run_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(WaOrderCandidateItem::class, 'candidate_id');
    }

    public function importedOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'imported_order_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function duplicateOfCandidate(): BelongsTo
    {
        return $this->belongsTo(self::class, 'duplicate_of_candidate_id');
    }

    public function duplicateOfOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'duplicate_of_order_id');
    }
}
