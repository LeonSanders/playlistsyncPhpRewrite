<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OAuthState extends Model
{
    protected $table = 'oauth_states';

    protected $fillable = [
        'state',
        'user_id',
        'service',
        'expires_at',
        'code_verifier',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
    ];
}
