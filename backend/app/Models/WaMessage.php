<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WaMessage extends Model
{
    protected $fillable = [
        'wablas_message_id',
        'group_id',
        'group_name',
        'sender_phone',
        'sender_name',
        'message_type',
        'body',
        'media_url',
        'is_from_me',
        'sent_at',
        'raw_payload',
    ];

    protected $casts = [
        'is_from_me' => 'boolean',
        'sent_at' => 'datetime',
    ];
}
