<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserConnection extends Model
{
    protected $table = 'user_connections';

    protected $fillable = [
        'user_id',
        'service',
        'access_token',
        'refresh_token',
        'expires_at',
        'service_user_id',
        'display_name',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
    ];
}
