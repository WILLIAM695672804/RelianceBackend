<?php

namespace App\Modules\Auth\Services;

use App\Modules\Auth\Models\TrustedDevice;
use App\Modules\Auth\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * Code 2FA demandé une seule fois par appareil. Le site conserve le jeton dans un cookie httpOnly ;
 * l'application mobile, qui efface ses cookies à la déconnexion, le reçoit et le renvoie dans le corps.
 * Le mot de passe reste exigé à chaque connexion : le jeton ne remplace que le second facteur.
 */
class TrustedDeviceService
{
    /** Durée glissante, prolongée à chaque connexion. */
    private const DAYS = 365;

    public const COOKIE_PREFIX = 'reliance_device_';

    public function recognizes(User $user, Request $request): bool
    {
        $token = $this->tokenFrom($user, $request);
        $device = $token ? $this->find($user, $token) : null;
        if (!$device) {
            return false;
        }
        $device->update(['last_used_at' => now(), 'expires_at' => now()->addDays(self::DAYS)]);
        $this->queueCookie($user, $token);

        return true;
    }

    /** Enregistre l'appareil et renvoie son jeton, à ne transmettre qu'à l'application mobile. */
    public function trust(User $user, Request $request): string
    {
        TrustedDevice::where('user_id', $user->id)->where('expires_at', '<=', now())->delete();

        $token = Str::random(64);
        TrustedDevice::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            'last_used_at' => now(),
            'expires_at' => now()->addDays(self::DAYS),
        ]);
        $this->queueCookie($user, $token);

        return $token;
    }

    /** Mot de passe changé ou 2FA désactivée : tous les appareils devront de nouveau être vérifiés. */
    public function forgetAll(User $user): void
    {
        TrustedDevice::where('user_id', $user->id)->delete();
    }

    /** @return array{device_token?: string} */
    public static function payload(Request $request, ?string $token): array
    {
        return $token && $request->boolean('wants_device_token') ? ['device_token' => $token] : [];
    }

    /** Un cookie par compte : plusieurs personnes peuvent partager un navigateur. */
    public static function cookieName(User $user): string
    {
        return self::COOKIE_PREFIX . substr(hash('sha256', (string) $user->id), 0, 16);
    }

    private function tokenFrom(User $user, Request $request): ?string
    {
        $token = $request->input('device_token') ?? $request->cookie(self::cookieName($user));

        return is_string($token) && strlen($token) === 64 ? $token : null;
    }

    private function find(User $user, string $token): ?TrustedDevice
    {
        return TrustedDevice::where('user_id', $user->id)
            ->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', now())
            ->first();
    }

    private function queueCookie(User $user, string $token): void
    {
        Cookie::queue(Cookie::make(self::cookieName($user), $token, self::DAYS * 24 * 60));
    }
}
