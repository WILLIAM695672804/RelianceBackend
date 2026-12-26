<?php

namespace App\Modules\Auth\Services;

use Illuminate\Support\Facades\Http;

/**
 * Dialogue OpenID Connect avec Google et Apple (code d'autorisation, `state`, `nonce`, PKCE).
 */
class OpenIdProvider
{
    private const ENDPOINTS = [
        'google' => [
            'authorize' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token' => 'https://oauth2.googleapis.com/token',
            'issuers' => ['https://accounts.google.com', 'accounts.google.com'],
            'scope' => 'openid email profile',
        ],
        'apple' => [
            'authorize' => 'https://appleid.apple.com/auth/authorize',
            'token' => 'https://appleid.apple.com/auth/token',
            'issuers' => ['https://appleid.apple.com'],
            'scope' => 'name email',
        ],
    ];

    private const CLOCK_SKEW = 60;

    /** Fournisseurs dont tous les identifiants sont renseignés. @return string[] */
    public function available(): array
    {
        return array_values(array_filter(array_keys(self::ENDPOINTS), fn ($name) => $this->isConfigured($name)));
    }

    public function isConfigured(string $provider): bool
    {
        $required = [
            'google' => ['client_id', 'client_secret'],
            'apple' => ['client_id', 'team_id', 'key_id', 'private_key'],
        ][$provider] ?? null;

        return $required !== null
            && collect($required)->every(fn ($key) => filled(config("services.$provider.$key")));
    }

    public function authorizationUrl(string $provider, string $state, string $nonce, string $verifier): string
    {
        $query = [
            'client_id' => config("services.$provider.client_id"),
            'redirect_uri' => $this->redirectUri($provider),
            'response_type' => 'code',
            'scope' => self::ENDPOINTS[$provider]['scope'],
            'state' => $state,
            'nonce' => $nonce,
        ];
        $query += $provider === 'apple'
            // Apple impose le retour par formulaire dès que le nom ou l'adresse sont demandés.
            ? ['response_mode' => 'form_post']
            : [
                'code_challenge' => self::base64Url(hash('sha256', $verifier, true)),
                'code_challenge_method' => 'S256',
                'prompt' => 'select_account',
            ];

        return self::ENDPOINTS[$provider]['authorize'] . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Échange le code d'autorisation contre l'identité vérifiée.
     *
     * @return array{id: string, email: ?string, email_verified: bool, name: ?string}
     */
    public function identity(string $provider, string $code, string $nonce, string $verifier): array
    {
        $response = Http::asForm()->timeout(10)->post(self::ENDPOINTS[$provider]['token'], [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => config("services.$provider.client_id"),
            'client_secret' => $provider === 'apple' ? $this->appleClientSecret() : config('services.google.client_secret'),
            'redirect_uri' => $this->redirectUri($provider),
        ] + ($provider === 'google' ? ['code_verifier' => $verifier] : []));

        if (!$response->successful() || !is_string($response->json('id_token'))) {
            // Le corps n'est pas repris : il pourrait contenir un jeton.
            throw new SocialAuthException('failed', "Échange du code refusé par $provider ({$response->status()})");
        }

        $claims = $this->claims($provider, $response->json('id_token'), $nonce);

        return [
            'id' => (string) $claims['sub'],
            'email' => isset($claims['email']) ? mb_strtolower((string) $claims['email']) : null,
            // Apple transmet ce booléen sous forme de chaîne.
            'email_verified' => filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'name' => isset($claims['name']) ? (string) $claims['name'] : null,
        ];
    }

    /**
     * Contrôle le jeton d'identité. Il provient directement du fournisseur, en TLS : OpenID Connect
     * Core § 3.1.3.7 dispense alors de vérifier la signature, non les autres revendications.
     */
    private function claims(string $provider, string $token, string $nonce): array
    {
        $payload = explode('.', $token)[1] ?? '';
        $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);

        $valid = is_array($claims)
            && filled($claims['sub'] ?? null)
            && in_array($claims['iss'] ?? null, self::ENDPOINTS[$provider]['issuers'], true)
            && ($claims['aud'] ?? null) === config("services.$provider.client_id")
            && (int) ($claims['exp'] ?? 0) > time() - self::CLOCK_SKEW
            && is_string($claims['nonce'] ?? null)
            && hash_equals($nonce, $claims['nonce']);

        if (!$valid) {
            throw new SocialAuthException('failed', "Jeton d'identité $provider non conforme");
        }

        return $claims;
    }

    private function redirectUri(string $provider): string
    {
        return rtrim((string) config('services.social.callback_base'), '/') . "/api/v1/auth/social/$provider/callback";
    }

    /** Secret client d'Apple : jeton ES256 de courte durée signé par la clé privée du compte développeur. */
    private function appleClientSecret(): string
    {
        $config = config('services.apple');
        $encode = fn (array $part) => self::base64Url((string) json_encode($part, JSON_UNESCAPED_SLASHES));
        $unsigned = $encode(['alg' => 'ES256', 'kid' => $config['key_id']]) . '.' . $encode([
            'iss' => $config['team_id'],
            'iat' => time(),
            'exp' => time() + 300,
            'aud' => 'https://appleid.apple.com',
            'sub' => $config['client_id'],
        ]);

        // La clé tient sur une ligne du fichier .env, ses sauts de ligne notés « \n ».
        $key = openssl_pkey_get_private(str_replace('\n', "\n", $config['private_key']));
        if ($key === false || !openssl_sign($unsigned, $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new SocialAuthException('failed', 'Clé privée Apple illisible');
        }

        return $unsigned . '.' . self::base64Url(self::rawSignature($der));
    }

    /** Signature ECDSA DER d'OpenSSL ramenée à la forme brute R‖S (64 octets) exigée par JWS. */
    private static function rawSignature(string $der): string
    {
        $offset = 2;
        $raw = '';
        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $raw .= str_pad(ltrim(substr($der, $offset + 2, $length), "\0"), 32, "\0", STR_PAD_LEFT);
            $offset += 2 + $length;
        }

        return $raw;
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
