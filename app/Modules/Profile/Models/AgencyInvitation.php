<?php

namespace App\Modules\Profile\Models;

use App\Modules\Auth\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Invitation d'un technicien à rejoindre une agence : seule son acceptation crée l'adhésion. */
class AgencyInvitation extends Model
{
    use HasUuids;

    public const VALIDITY_DAYS = 14;

    protected $fillable = ['agency_id', 'technician_id', 'invited_by', 'contact', 'role', 'status', 'expires_at', 'responded_at'];

    protected $casts = ['expires_at' => 'datetime', 'responded_at' => 'datetime'];

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    public function scopeOpen(Builder $query): void
    {
        $query->where('status', 'pending')->where('expires_at', '>', now());
    }

    /** Invitations d'un technicien, y compris celles envoyées à son contact avant son inscription. */
    public function scopeAddressedTo(Builder $query, User $user): void
    {
        $query->where(function ($q) use ($user) {
            $q->where('technician_id', $user->id)->orWhere(function ($q) use ($user) {
                $phone = self::phoneDigits($user->phone);
                // Une adresse non vérifiée ne prouve pas que l'invitation est bien la sienne.
                $email = $user->email_verified_at ? mb_strtolower($user->email) : '';
                $q->whereNull('technician_id')->where(function ($q) use ($email, $phone) {
                    $q->where('contact', $email);
                    if ($phone) {
                        $q->orWhereRaw(self::phoneSql('contact') . ' = ?', [$phone]);
                    }
                });
            });
        });
    }

    /** État présenté : une invitation en attente dont le délai est passé est expirée. */
    public function currentStatus(): string
    {
        return $this->status === 'pending' && $this->expires_at->isPast() ? 'expired' : $this->status;
    }

    /** Neuf derniers chiffres : un numéro camerounais avec ou sans indicatif désigne la même ligne. */
    public static function phoneDigits(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);

        return strlen($digits) >= 9 ? substr($digits, -9) : null;
    }

    /** Équivalent SQL de {@see phoneDigits()} ; une adresse de courriel ne donne aucun numéro. */
    public static function phoneSql(string $column): string
    {
        return "CASE WHEN {$column} NOT LIKE '%@%' THEN RIGHT(REGEXP_REPLACE({$column}, '\\D', '', 'g'), 9) END";
    }
}
