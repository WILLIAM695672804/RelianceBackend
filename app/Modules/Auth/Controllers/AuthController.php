<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Requests\RegisterRequest;
use App\Modules\Auth\Requests\LoginRequest;
use App\Modules\Auth\Services\TrustedDeviceService;
use App\Modules\Profile\Models\Agency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use PragmaRX\Google2FA\Google2FA;

class AuthController extends Controller
{
    /**
     * Inscription
     */
    public function register(RegisterRequest $request)
    {
        $roleName = $request->role ?? 'client';
        // Le compte et son agence sont créés ensemble, ou pas du tout.
        $user = DB::transaction(function () use ($request, $roleName) {
            $user = User::create([
                'name'     => $request->name,
                'email'    => $request->email,
                'phone'    => $request->phone,
                'password' => Hash::make($request->password),
            ]);
            $user->assignRole($roleName);

            // Techniciens require admin approval before being listed
            if ($roleName === 'technicien') {
                $user->verified = false;
                $user->save();
            }

            // Meta Data Builder
            $meta = [];

            // Informations métier additionnelles stockées directement en metadata JSON
            if ($roleName === 'technicien') {
                $meta['bio'] = $request->bio;
                $meta['competences_intro'] = $request->competences;
            } elseif ($roleName === 'agence') {
                $meta['agency_name'] = $request->agency_name;
                $meta['address'] = $request->address;
                $meta['description'] = $request->description;
            }

            if(!empty($meta)) {
                $user->meta = $meta;
                $user->save();
            }

            if ($roleName === 'agence') {
                Agency::createFor($user, [
                    'name' => $request->agency_name,
                    'description' => $request->description,
                    'address' => $request->address,
                    'contact_email' => $user->email,
                    'contact_phone' => $user->phone,
                ]);
            }

            return $user;
        });

        Auth::guard('web')->login($user);
        request()->session()->regenerate();

        // Charger le rôle
        $user->load('roles');

        event(new \App\Events\Admin\NewUserRegistered($user));

        // Lien de vérification envoyé dès la création du compte ; un échec SMTP ne doit pas
        // faire échouer l'inscription (renvoi possible via /auth/email/verification-notification).
        try {
            $user->sendEmailVerificationNotification();
        } catch (\Throwable $e) {
            Log::warning('Envoi du lien de vérification échoué', ['user_id' => $user->id, 'erreur' => $e->getMessage()]);
        }

        return response()->json([
            'message' => 'Inscription réussie',
            'user'    => $user,
        ], 201);
    }

    /**
     * Connexion
     */
    public function login(LoginRequest $request, TrustedDeviceService $devices)
    {
        $user = User::where('email', $request->email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            Log::warning('Login failed', [
                'email' => $request->email,
                'ip' => $request->ip(),
            ]);
            return response()->json([
                'message' => 'Identifiants invalides'
            ], 401);
        }

        if (!$user->is_active) {
            return response()->json([
                'message' => 'Compte désactivé'
            ], 403);
        }

        // La connexion exige une adresse e-mail vérifiée (le lien est envoyé à l'inscription).
        if (!$user->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'Adresse e-mail non vérifiée : cliquez sur le lien reçu par e-mail.',
                'requires_email_verification' => true,
                'email' => $user->email,
            ], 403);
        }

        // Le code n'est demandé qu'à la première connexion depuis un appareil.
        $deviceToken = null;
        if ($user->two_factor_enabled && !$devices->recognizes($user, $request)) {
            if (!$request->code) {
                return response()->json([
                    'message' => 'Code 2FA requis',
                    'requires_2fa' => true
                ], 403);
            }

            $google2fa = new Google2FA();
            $secret = decrypt($user->two_factor_secret);
            
            if (!$google2fa->verifyKey($secret, $request->code)) {
                Log::warning('Login failed (2FA)', [
                    'email' => $request->email,
                    'ip' => $request->ip(),
                ]);
                return response()->json([
                    'message' => 'Code 2FA invalide'
                ], 401);
            }
            $deviceToken = $devices->trust($user, $request);
        }

        Auth::guard('web')->login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        // Update last_login timestamp
        $user->update(['last_login' => now()]);

        Log::info('Login success', [
            'user_id' => $user->id,
            'ip' => $request->ip(),
        ]);

        // Charger les relations
        $user->load('roles');

        return response()->json([
            'message' => 'Connexion réussie',
            'user'    => $user,
            'requires_2fa_setup' => \App\Http\Middleware\RequireTwoFactorForClients::doitActiver($user),
            ...TrustedDeviceService::payload($request, $deviceToken),
        ]);
    }

    /**
     * Déconnexion
     */
    public function logout(\Illuminate\Http\Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'message' => 'Déconnexion réussie'
        ]);
    }

    /**
     * Utilisateur connecté
     */
    public function me()
    {
        $user = auth()->user();
        $user->load('roles');

        return response()->json([
            'user' => $user,
            'requires_2fa_setup' => \App\Http\Middleware\RequireTwoFactorForClients::doitActiver($user),
        ]);
    }
}

