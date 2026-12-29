<?php

namespace App\Modules\Notification\Services;

use App\Modules\Notification\Models\PushToken;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Envoi direct par Firebase Cloud Messaging (API HTTP v1), sans intermédiaire.
 *
 * Messages « data » uniquement : l'application les met en forme elle-même, y compris fermée
 * (format lu par expo-notifications, et clé `live` pour le suivi en direct).
 */
class FcmClient
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function configured(): bool
    {
        return $this->account() !== null;
    }

    /** L'utilisateur a-t-il au moins un téléphone joignable ? */
    public function reaches(string $userId): bool
    {
        return $this->configured() && $this->tokens($userId)->exists();
    }

    /**
     * Envoi différé après la réponse HTTP : une panne de Google ne ralentit pas l'utilisateur.
     *
     * @param array<string, string> $data
     */
    public function sendAfterResponse(string $userId, array $data, bool $urgent = true, int $ttl = 86400): void
    {
        if ($this->reaches($userId)) {
            $sent = false;
            app()->terminating(function () use (&$sent, $userId, $data, $urgent, $ttl) {
                // Un processus durable rejoue ses rappels de fin : une alerte ne part qu'une fois.
                if (!$sent) {
                    $sent = true;
                    $this->send($userId, $data, $urgent, $ttl);
                }
            });
        }
    }

    /** @param array<string, string> $data */
    public function send(string $userId, array $data, bool $urgent = true, int $ttl = 86400): void
    {
        try {
            $account = $this->account();
            $bearer = $account ? $this->accessToken($account) : null;
            if (!$bearer) {
                return;
            }

            $url = "https://fcm.googleapis.com/v1/projects/{$account['project_id']}/messages:send";
            foreach ($this->tokens($userId)->get() as $token) {
                $response = Http::timeout(5)->withToken($bearer)->post($url, ['message' => [
                    'token' => $token->token,
                    'data' => $data,
                    'android' => ['priority' => $urgent ? 'HIGH' : 'NORMAL', 'ttl' => "{$ttl}s"],
                ]]);
                $this->settle($token, $response);
            }
        } catch (\Throwable $e) {
            Log::warning('Notification Firebase non envoyée', ['error' => $e::class]);
        }
    }

    private function settle(PushToken $token, Response $response): void
    {
        if ($response->successful()) {
            return;
        }
        // Application désinstallée ou jeton remplacé : ne plus l'employer.
        if ($response->json('error.details.0.errorCode') === 'UNREGISTERED' || $response->status() === 404) {
            $token->delete();

            return;
        }
        Log::warning('Notification Firebase refusée', [
            'status' => $response->status(), 'reason' => $response->json('error.status'),
        ]);
    }

    private function tokens(string $userId)
    {
        return PushToken::where('user_id', $userId)->where('provider', 'fcm')->where('device_type', 'android');
    }

    /** Compte de service : chemin du fichier JSON, ou son contenu en base64. */
    private function account(): ?array
    {
        $value = (string) config('services.fcm.credentials');
        if ($value === '') {
            return null;
        }
        $json = is_file($value) ? file_get_contents($value) : base64_decode($value, true);
        $account = json_decode((string) $json, true);

        return isset($account['project_id'], $account['client_email'], $account['private_key']) ? $account : null;
    }

    private function accessToken(array $account): ?string
    {
        $key = 'fcm_token_' . sha1($account['client_email']);
        if ($cached = Cache::get($key)) {
            return $cached;
        }

        $encode = fn (string $part) => rtrim(strtr(base64_encode($part), '+/', '-_'), '=');
        $now = time();
        $unsigned = $encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $encode(json_encode([
            'iss' => $account['client_email'], 'scope' => self::SCOPE,
            'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
        ]));
        if (!openssl_sign($unsigned, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
            Log::warning('Clé Firebase illisible');

            return null;
        }

        $response = Http::timeout(5)->asForm()->post('https://oauth2.googleapis.com/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $unsigned . '.' . $encode($signature),
        ]);
        $token = $response->json('access_token');
        if (!$token) {
            Log::warning('Jeton Firebase refusé', ['status' => $response->status()]);

            return null;
        }
        Cache::put($key, $token, now()->addMinutes(50));

        return $token;
    }
}
