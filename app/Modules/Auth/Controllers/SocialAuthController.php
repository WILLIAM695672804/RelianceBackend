<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTwoFactorForClients;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\OpenIdProvider;
use App\Modules\Auth\Services\SocialAccountResolver;
use App\Modules\Auth\Services\SocialAuthException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use PragmaRX\Google2FA\Google2FA;

/**
 * Connexion et inscription par Google ou Apple pour l'application mobile.
 *
 * 1. `start` : l'application reçoit l'adresse à ouvrir et un secret, qu'elle conserve.
 * 2. `callback` : le fournisseur rappelle le serveur, qui remet à l'application un code éphémère.
 * 3. `exchange` : le code n'ouvre la session qu'accompagné du secret ; intercepté seul, il est inutile.
 */
class SocialAuthController extends Controller
{
    private const ATTEMPT_TTL = 600;
    private const MAX_TRIES = 5;

    public function __construct(
        private readonly OpenIdProvider $openId,
        private readonly SocialAccountResolver $accounts,
    ) {
    }

    /** Fournisseurs utilisables : l'application masque les autres. */
    public function providers()
    {
        return response()->json(['providers' => $this->openId->available()]);
    }

    public function start(Request $request, string $provider)
    {
        $request->validate(['scheme' => ['required', Rule::in(config('services.social.app_schemes'))]]);
        if (!$this->openId->isConfigured($provider)) {
            return response()->json(['message' => 'Ce mode de connexion est indisponible.'], 503);
        }

        [$state, $secret, $nonce, $verifier] = array_map(fn () => Str::random(64), range(1, 4));
        Cache::put($this->key('state', $state), [
            'provider' => $provider,
            'scheme' => $request->scheme,
            'secret_hash' => hash('sha256', $secret),
            'nonce' => $nonce,
            'verifier' => $verifier,
        ], self::ATTEMPT_TTL);

        return response()->json([
            'url' => $this->openId->authorizationUrl($provider, $state, $nonce, $verifier),
            'secret' => $secret,
        ]);
    }

    public function callback(Request $request, string $provider)
    {
        $attempt = Cache::pull($this->key('state', (string) $request->input('state')));
        if (!$attempt || $attempt['provider'] !== $provider) {
            return $this->backToApp(config('services.social.app_schemes')[0], ['error' => 'expired']);
        }
        if (!is_string($request->input('code'))) {
            return $this->backToApp($attempt['scheme'], ['error' => 'cancelled']);
        }

        try {
            $identity = $this->openId->identity($provider, $request->input('code'), $attempt['nonce'], $attempt['verifier']);
        } catch (\Throwable $e) {
            Log::warning('Connexion sociale échouée', ['fournisseur' => $provider, 'erreur' => $e->getMessage()]);

            return $this->backToApp($attempt['scheme'], ['error' => 'failed']);
        }

        if ($provider === 'apple') {
            $identity['name'] = $this->appleName($request);
        }
        $identity['name'] = $identity['name'] ? mb_substr(trim($identity['name']), 0, 255) : null;

        $code = Str::random(64);
        Cache::put($this->key('code', $code), [
            'provider' => $provider,
            'secret_hash' => $attempt['secret_hash'],
            'identity' => $identity,
        ], self::ATTEMPT_TTL);

        return $this->backToApp($attempt['scheme'], ['code' => $code]);
    }

    public function exchange(Request $request)
    {
        $data = $request->validate([
            'code' => 'required|string|size:64',
            'secret' => 'required|string|size:64',
            // Nécessaire à la création d'un compte ; absent, l'application le demande.
            'role' => 'nullable|in:client,technicien,agence',
            'two_factor_code' => 'nullable|string',
            'device_token' => 'nullable|string',
            'wants_device_token' => 'sometimes|boolean',
        ]);
        $key = $this->key('code', $data['code']);

        // Deux envois simultanés du même code ne doivent ouvrir qu'une session.
        return Cache::lock("$key:verrou", 15)->block(5, fn () => $this->consume($request, $key, $data));
    }

    private function consume(Request $request, string $key, array $data)
    {
        $ticket = Cache::get($key);
        if (!$ticket || !hash_equals($ticket['secret_hash'], hash('sha256', $data['secret']))) {
            return $this->refuse('expired', 'Cette tentative de connexion a expiré, recommencez.', 410);
        }
        Cache::add("$key:essais", 0, self::ATTEMPT_TTL);
        if (Cache::increment("$key:essais") > self::MAX_TRIES) {
            Cache::forget($key);

            return $this->refuse('expired', 'Trop de tentatives, recommencez.', 410);
        }

        ['provider' => $provider, 'identity' => $identity] = $ticket;
        try {
            $user = $this->accounts->find($provider, $identity);
        } catch (SocialAuthException $e) {
            Cache::forget($key);

            return $this->refuse($e->reason, $e->reason === 'disabled'
                ? 'Compte désactivé'
                : 'Votre adresse électronique n\'est pas vérifiée auprès de ce fournisseur.', 403);
        }

        $created = false;
        if (!$user) {
            if (empty($data['role'])) {
                return $this->refuse('role_required', 'Choisissez un type de compte.', 409);
            }
            $user = $this->accounts->create($provider, $identity, $data['role']);
            $created = true;
        } else {
            $devices = app(\App\Modules\Auth\Services\TrustedDeviceService::class);
            $known = !$user->two_factor_enabled || $devices->recognizes($user, $request);
            if (!$known && !$this->validTotp($user, $data['two_factor_code'] ?? null)) {
                return empty($data['two_factor_code'])
                    ? response()->json(['message' => 'Code 2FA requis', 'requires_2fa' => true], 403)
                    : response()->json(['message' => 'Code 2FA invalide'], 401);
            }
            if (!$known) {
                $deviceToken = $devices->trust($user, $request);
            }
            $this->accounts->link($user, $provider, $identity);
        }

        Cache::forget($key);
        Auth::guard('web')->login($user, true);
        $request->session()->regenerate();
        $user->update(['last_login' => now()]);
        // Relu en base : un compte tout juste créé ignore encore les valeurs par défaut des colonnes.
        $user->refresh()->load('roles');
        if ($created) {
            event(new \App\Events\Admin\NewUserRegistered($user));
        }
        Log::info('Connexion sociale réussie', ['user_id' => $user->id, 'fournisseur' => $provider, 'création' => $created]);

        return response()->json([
            'message' => $created ? 'Inscription réussie' : 'Connexion réussie',
            'user' => $user,
            'created' => $created,
            'requires_2fa_setup' => RequireTwoFactorForClients::doitActiver($user),
            ...\App\Modules\Auth\Services\TrustedDeviceService::payload($request, $deviceToken ?? null),
        ], $created ? 201 : 200);
    }

    private function validTotp(User $user, ?string $code): bool
    {
        return filled($code) && (new Google2FA())->verifyKey(decrypt($user->two_factor_secret), $code) !== false;
    }

    /** Apple joint le nom au premier retour seulement, hors du jeton d'identité. */
    private function appleName(Request $request): ?string
    {
        $raw = $request->input('user');
        $name = is_string($raw) ? (json_decode($raw, true)['name'] ?? []) : [];
        $parts = is_array($name) ? [$name['firstName'] ?? null, $name['lastName'] ?? null] : [];

        return trim(implode(' ', array_filter($parts, 'is_string'))) ?: null;
    }

    private function refuse(string $reason, string $message, int $status)
    {
        return response()->json(['message' => $message, 'reason' => $reason], $status);
    }

    /** Page de retour : ouvre l'application, avec un bouton si le navigateur exige un geste. */
    private function backToApp(string $scheme, array $query)
    {
        return response()
            ->view('auth.retour-application', ['url' => "$scheme://social?" . http_build_query($query)])
            ->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    private function key(string $kind, string $value): string
    {
        return "connexion-sociale:$kind:" . hash('sha256', $value);
    }
}
