<?php

namespace App\Modules\Auth\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Appareil sur lequel le code 2FA a déjà été vérifié ; seul le condensat de son jeton est conservé. */
class TrustedDevice extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'token_hash', 'user_agent', 'last_used_at', 'expires_at'];

    protected $casts = ['last_used_at' => 'datetime', 'expires_at' => 'datetime'];

    protected $hidden = ['token_hash'];
}
