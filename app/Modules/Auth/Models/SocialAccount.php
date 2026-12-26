<?php

namespace App\Modules\Auth\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Identité Google ou Apple rattachée à un compte. */
class SocialAccount extends Model
{
    use HasUuids;

    protected $fillable = ['user_id', 'provider', 'provider_id', 'email'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
