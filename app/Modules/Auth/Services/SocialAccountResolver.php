<?php

namespace App\Modules\Auth\Services;

use App\Modules\Auth\Models\SocialAccount;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Rapproche une identité Google ou Apple d'un compte Reliance, ou crée ce compte. */
class SocialAccountResolver
{
    /** Compte existant, ou `null` s'il reste à créer. */
    public function find(string $provider, array $identity): ?User
    {
        $link = SocialAccount::where('provider', $provider)->where('provider_id', $identity['id'])->first();
        if ($link) {
            // Un compte supprimé reste rattaché : il ne doit pas être recréé.
            return $this->ensureUsable(User::withTrashed()->find($link->user_id));
        }

        // Sans adresse certifiée par le fournisseur, aucun rapprochement n'est sûr.
        if (!$identity['email'] || !$identity['email_verified']) {
            throw new SocialAuthException('email_unverified');
        }

        $user = User::withTrashed()->whereRaw('lower(email) = ?', [$identity['email']])->first();
        if (!$user) {
            return null;
        }

        return $this->ensureUsable($user);
    }

    /** Rattache l'identité au compte ; à n'appeler qu'une fois tous les contrôles franchis. */
    public function link(User $user, string $provider, array $identity): void
    {
        DB::transaction(function () use ($user, $provider, $identity) {
            SocialAccount::firstOrCreate(
                ['provider' => $provider, 'provider_id' => $identity['id']],
                ['user_id' => $user->id, 'email' => $identity['email']],
            );

            if (!$user->hasVerifiedEmail()) {
                // Le compte a pu être ouvert par un tiers avec l'adresse d'autrui : son mot de passe
                // et ses sessions durables sont révoqués avant de le remettre au titulaire réel.
                $user->forceFill([
                    'password' => Hash::make(Str::random(64)),
                    'remember_token' => Str::random(60),
                    'email_verified_at' => now(),
                ])->save();
            }
        });
    }

    public function create(string $provider, array $identity, string $role): User
    {
        return DB::transaction(function () use ($provider, $identity, $role) {
            $user = new User([
                'name' => $identity['name'] ?: 'Utilisateur Reliance',
                'email' => $identity['email'],
                // Aucun mot de passe connu : « mot de passe oublié » permet d'en définir un.
                'password' => Hash::make(Str::random(64)),
            ]);
            // Apple ne transmet le nom qu'à la première autorisation : à compléter dans le profil.
            $user->meta = $identity['name'] ? null : ['name_missing' => true];
            $user->forceFill(['email_verified_at' => now()]);
            if ($role === 'technicien') {
                $user->verified = false;
            }
            $user->save();
            $user->assignRole($role);

            SocialAccount::create([
                'user_id' => $user->id,
                'provider' => $provider,
                'provider_id' => $identity['id'],
                'email' => $identity['email'],
            ]);

            return $user;
        });
    }

    private function ensureUsable(?User $user): User
    {
        if (!$user || $user->trashed() || $user->is_active === false) {
            throw new SocialAuthException('disabled');
        }
        // L'administration reste réservée à l'espace web, par mot de passe.
        if ($user->hasRole('admin')) {
            throw new SocialAuthException('disabled');
        }

        return $user;
    }
}
