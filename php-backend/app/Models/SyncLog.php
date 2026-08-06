<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SyncLog extends Model
{
    protected $table = 'sync_logs';

    protected $fillable = [
        'mapping_id',
        'user_id',
        'started_at',
        'completed_at',
        'tracks_added',
        'tracks_removed',
        'tracks_skipped',
        'error_message',
        'trigger',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];
}
