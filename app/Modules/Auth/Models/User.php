<?php

namespace App\Modules\Auth\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Modules\Kyc\Models\KycDocument;
// use OwenIt\Auditing\Contracts\Auditable as AuditableContract; // Désactivé temporairement
// use OwenIt\Auditing\Auditable; // Désactivé temporairement

/**
 * @method bool hasVerifiedEmail()
 * @method void sendEmailVerificationNotification()
 */

class User extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens, Notifiable, SoftDeletes, HasRoles;

    protected $table = 'users';
    protected $guard_name = 'api';
    protected $keyType = 'string';
    public $incrementing = false;

    // Les attributs d'état (is_active, verified, 2FA, réputation) sont exclus de l'assignation de masse :
    // ils ne s'écrivent que par forceFill() ou affectation explicite, jamais depuis une requête.
    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'avatar_url',
        'last_login',
        'meta',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        // Secret TOTP (chiffré) : ne doit jamais quitter le serveur dans une réponse JSON.
        'two_factor_secret',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'is_active' => 'boolean',
        'two_factor_enabled' => 'boolean',
        'verified' => 'boolean',
        'last_login' => 'datetime',
        'rating' => 'decimal:2',
        'meta' => 'array',
    ];

    protected static function booted()
    {
        static::creating(function ($user) {
            if (!$user->id) {
                $user->id = (string) Str::uuid();
            }
        });

        static::created(function ($user) {
            // Only create wallets for clients, techniciens and agencies — not admins
            if (!$user->hasRole('admin')) {
                \App\Modules\Finance\Models\Wallet::create([
                    'user_id' => $user->id,
                    'balance' => 0,
                    'currency' => 'XAF'
                ]);
            }
        });
    }
    /**
     * Adresse complète de la photo de profil. La base contient, selon l'ancienneté du compte, un chemin
     * (« avatars/x.jpg ») ou une adresse absolue : toutes les réponses passent par cette seule lecture.
     */
    public function getAvatarUrlAttribute(?string $value): ?string
    {
        if (!$value) {
            return null;
        }
        $path = self::storedAvatarPath($value);

        return $path ? Storage::disk('public')->url($path) : $value;
    }

    /** Enregistre une nouvelle photo et supprime la précédente si elle est hébergée ici. */
    public function replaceAvatar(UploadedFile $file): void
    {
        $previous = self::storedAvatarPath($this->getRawOriginal('avatar_url'));
        $this->avatar_url = $file->store('avatars', 'public');
        $this->save();

        if ($previous) {
            Storage::disk('public')->delete($previous);
        }
    }

    /** Chemin sur le disque public, ou `null` pour une photo externe (compte Google, par exemple). */
    private static function storedAvatarPath(?string $value): ?string
    {
        if (!$value) {
            return null;
        }
        if (!preg_match('#^https?://#', $value)) {
            return ltrim($value, '/');
        }

        return preg_match('#/storage/(avatars/[^/?]+)$#', $value, $m) ? $m[1] : null;
    }

    public function kycDocuments()
    {
        return $this->hasMany(KycDocument::class);
    }
    public function hasApprovedKyc(): bool
    {
        // Toutes les pièces attendues, et non une seule : un refus retire la mention.
        return array_unique(array_values(\App\Modules\Kyc\Models\KycDocument::overview($this->id))) === ['approved'];
    }

    public function agencyMemberships()
    {
        return $this->hasMany(\App\Modules\Profile\Models\AgencyMembership::class);
    }

    /** Agence affichée à côté du nom d'un technicien ; `null` si indépendant ou si elle n'est pas validée. */
    public function agencyMention(): ?array
    {
        return $this->agencyMemberships->map->agency->first(fn ($agency) => $agency?->validated_at !== null)?->only(['id', 'name']);
    }

    public function wallet()
    {
        // Portefeuille principal (XAF) ; les autres devises : voir wallets().
        return $this->hasOne(\App\Modules\Finance\Models\Wallet::class)->where('currency', 'XAF');
    }

    public function wallets()
    {
        return $this->hasMany(\App\Modules\Finance\Models\Wallet::class);
    }

    public function skills()
    {
        return $this->belongsToMany(\App\Modules\Profile\Models\Skill::class, 'technician_skills', 'user_id', 'skill_id')
                    ->using(\App\Modules\Profile\Models\TechnicianSkill::class)
                    ->withPivot('id', 'proficiency', 'hourly_rate', 'travel_fee', 'meta')
                    ->withTimestamps();
    }

    public function locations()
    {
        return $this->hasMany(\App\Modules\Profile\Models\Location::class);
    }

    public function schedule()
    {
        return $this->hasOne(\App\Modules\Schedule\Models\Schedule::class);
    }

    public function reviews()
    {
        return $this->hasMany(\App\Modules\Gamification\Models\Review::class, 'target_id');
    }

    public function badges()
    {
        return $this->belongsToMany(\App\Modules\Gamification\Models\Badge::class, 'user_badges', 'user_id', 'badge_id')
                    ->withPivot('awarded_at', 'meta');
    }

    public function reputationChanges()
    {
        return $this->hasMany(\App\Modules\Gamification\Models\ReputationChange::class);
    }

    public function quotes()
    {
        return $this->hasMany(\App\Modules\Operations\Models\Quote::class, 'issuer_id');
    }

    public function invoicesAsClient()
    {
        return $this->hasMany(\App\Modules\Operations\Models\Invoice::class, 'client_id');
    }

    public function invoicesAsIssuer()
    {
        return $this->hasMany(\App\Modules\Operations\Models\Invoice::class, 'issuer_id');
    }

    public function appointments()
    {
        return $this->hasMany(\App\Modules\Operations\Models\Appointment::class, 'technician_id');
    }

    public function technicianJobs()
    {
        return $this->hasMany(\App\Modules\Operations\Models\TechnicianJob::class, 'technician_id');
    }

    /**
     * Surcharge de l'envoi de la notification de vérification d'e-mail.
     */
    public function sendEmailVerificationNotification()
    {
        $this->notify(new \App\Notifications\VerifyEmailNotification());
    }

    /** Courriel de réinitialisation en français (le modèle par défaut de Laravel est en anglais). */
    public function sendPasswordResetNotification($token)
    {
        $this->notify(new \App\Notifications\ResetPasswordNotification($token));
    }
}
