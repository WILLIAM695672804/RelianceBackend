<?php

namespace App\Modules\Profile\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Agency extends Model
{
    use HasFactory;

    protected $table = 'agencies';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'name',
        'description',
        'contact_email',
        'contact_phone',
        'address',
    ];

    protected $casts = ['validated_at' => 'datetime'];

    protected static function booted()
    {
        static::creating(function ($agency) {
            if (!$agency->id) {
                $agency->id = (string) Str::uuid();
            }
        });
    }

    public function memberships()
    {
        return $this->hasMany(AgencyMembership::class, 'agency_id');
    }

    /**
     * Crée l'agence d'un compte et l'en nomme administrateur. Un compte n'en administre qu'une :
     * le verrou évite le doublon lors de deux envois simultanés, l'agence existante est alors rendue.
     */
    public static function createFor(User $owner, array $attributes): self
    {
        return DB::transaction(function () use ($owner, $attributes) {
            User::whereKey($owner->id)->lockForUpdate()->first();
            if ($existing = self::administeredBy($owner)) {
                return $existing;
            }
            $agency = self::create($attributes);
            AgencyMembership::create(['agency_id' => $agency->id, 'user_id' => $owner->id, 'role' => 'admin']);

            return $agency;
        });
    }

    public static function administeredBy(User $user): ?self
    {
        return self::whereHas('memberships', fn ($q) => $q->where('user_id', $user->id)->where('role', 'admin'))
            ->oldest()->first();
    }

    public function hasMember(string $userId): bool
    {
        return $this->memberships()->where('user_id', $userId)->exists();
    }

    /** Un administrateur de l'agence : le créateur l'est d'office. */
    public function isAdmin(string $userId): bool
    {
        return $this->memberships()
            ->where('user_id', $userId)
            ->where('role', 'admin')
            ->exists();
    }

    public function members()
    {
        return $this->belongsToMany(User::class, 'agency_memberships', 'agency_id', 'user_id')
                    ->withPivot('role', 'joined_at')
                    ->withTimestamps();
    }
}
