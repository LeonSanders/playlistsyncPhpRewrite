<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SyncMapping extends Model
{
    public const DIR_SOURCE_TO_TARGET = 'SourceToTarget';
    public const DIR_TARGET_TO_SOURCE = 'TargetToSource';
    public const DIR_BIDIRECTIONAL = 'Bidirectional';

    protected $table = 'sync_mappings';

    protected $fillable = [
        'user_id',
        'source_service',
        'source_playlist_id',
        'source_playlist_name',
        'target_service',
        'target_playlist_id',
        'target_playlist_name',
        'direction',
        'auto_sync',
        'last_synced_at',
        'last_sync_status',
    ];

    protected $casts = [
        'auto_sync' => 'boolean',
        'last_synced_at' => 'datetime',
    ];
}
