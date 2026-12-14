<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WaOrderCandidateItem extends Model
{
    protected $fillable = [
        'candidate_id',
        'product_id',
        'sku',
        'matched_name',
        'recipient_name',
        'quantity',
        'price_hint',
        'variant_ids',
        'variant_labels',
        'confidence',
        'resolution_status',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'price_hint' => 'decimal:2',
        'variant_ids' => 'array',
        'variant_labels' => 'array',
        'confidence' => 'decimal:2',
    ];

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(WaOrderCandidate::class, 'candidate_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
