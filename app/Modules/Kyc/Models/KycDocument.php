<?php

namespace App\Modules\Kyc\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use App\Modules\Auth\Models\User;
use App\Support\SignedFileUrl;

class KycDocument extends Model
{
    protected $table = 'kyc_documents';

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'user_id',
        'type',
        'file_path',
        'status',
        'rejection_reason',
        'validated_by',
    ];

    protected static function booted()
    {
        static::creating(function ($model) {
            if (!$model->id) {
                $model->id = (string) Str::uuid();
            }
        });
    }

    /** URL temporaire du fichier (stocké sur le disque privé), voir SignedFileUrl. */
    public function temporaryUrl(int $minutes = 10): string
    {
        return SignedFileUrl::make('kyc.fichier', 'kyc', $this->id, $minutes);
    }

    /** Pièces attendues d'un technicien, et leur nom pour l'utilisateur. */
    public const REQUIRED = [
        'cni' => 'Carte nationale d’identité',
        'photo' => 'Selfie',
        'casier' => 'Extrait de casier judiciaire',
        'cert' => 'Certificats professionnels',
    ];

    /**
     * État de chaque pièce attendue : missing, pending, approved ou rejected. Une pièce peut compter deux
     * fichiers (recto et verso) : un seul refus la refuse, jusqu'à un nouveau dépôt.
     *
     * @return array<string, string>
     */
    public static function overview(string $userId): array
    {
        $byType = static::where('user_id', $userId)->get()->groupBy('type');

        return array_map(function (string $type) use ($byType) {
            $all = $byType->get($type, collect());
            $resent = $all->filter(fn ($d) => $d->status === 'rejected'
                && $all->contains(fn ($o) => $o->created_at > $d->updated_at))->max('updated_at');
            $current = $resent ? $all->filter(fn ($d) => $d->created_at > $resent) : $all;

            return match (true) {
                $current->isEmpty() => 'missing',
                $current->contains('status', 'rejected') => 'rejected',
                $current->every(fn ($d) => $d->status === 'approved') => 'approved',
                default => 'pending',
            };
        }, array_combine(array_keys(self::REQUIRED), array_keys(self::REQUIRED)));
    }

    /**
     * Relation vers l'utilisateur
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }
}