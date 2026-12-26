<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\SocialAccount;
use App\Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** Connexion et inscription par Google et Apple. */
class SocialAuthTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['Referer' => 'http://127.0.0.1:5173'];
    private const BASE = '/api/v1/auth/social';

    private \OpenSSLAsymmetricKey $appleKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->artisan('db:seed', ['--class' => 'RolesAndPermissionsSeeder']);
        $this->appleKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($this->appleKey, $pem);
        config([
            'services.social.callback_base' => 'https://api.example.test',
            'services.google' => ['client_id' => 'google-id', 'client_secret' => 'google-secret'],
            'services.apple' => [
                'client_id' => 'cm.reliance.web', 'team_id' => 'TEAM', 'key_id' => 'KEY',
                'private_key' => str_replace("\n", '\n', $pem),
            ],
        ]);
    }

    /** @return array{0: array, 1: string} paramètres de l'adresse d'autorisation, secret */
    private function start(string $provider): array
    {
        $json = $this->postJson(self::BASE . "/$provider/start", ['scheme' => 'reliance'], self::HEADERS)->assertOk()->json();
        parse_str(parse_url($json['url'], PHP_URL_QUERY), $query);

        return [$query, $json['secret']];
    }

    private function fakeToken(string $provider, string $nonce, array $claims = []): void
    {
        $claims += [
            'iss' => $provider === 'google' ? 'https://accounts.google.com' : 'https://appleid.apple.com',
            'aud' => $provider === 'google' ? 'google-id' : 'cm.reliance.web',
            'exp' => time() + 600, 'nonce' => $nonce, 'sub' => "$provider-1",
            'email' => 'Awa@Example.test', 'email_verified' => $provider === 'google' ? true : 'true',
        ];
        $token = 'e30.' . rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=') . '.x';
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response(['id_token' => $token])]);
    }

    /** Paramètres du lien profond affiché par la page de retour. */
    private function linkOf($response): array
    {
        $response->assertOk();
        $this->assertSame(1, preg_match('/href="reliance:\/\/social\?([^"]+)"/', $response->getContent(), $found));
        parse_str(html_entity_decode($found[1]), $query);

        return $query;
    }

    /** Parcours complet jusqu'au code éphémère. @return array{code: string, secret: string} */
    private function ticket(string $provider = 'google', array $claims = [], array $extra = []): array
    {
        [$query, $secret] = $this->start($provider);
        $this->fakeToken($provider, $query['nonce'], $claims);
        $params = ['state' => $query['state'], 'code' => 'abc'] + $extra;
        $response = $provider === 'google'
            ? $this->get(self::BASE . '/google/callback?' . http_build_query($params))
            : $this->post(self::BASE . '/apple/callback', $params);

        return ['code' => $this->linkOf($response)['code'], 'secret' => $secret];
    }

    private function exchange(array $body)
    {
        return $this->postJson(self::BASE . '/exchange', $body, self::HEADERS);
    }

    private function user(array $attributes = []): User
    {
        $user = User::forceCreate($attributes + [
            'name' => 'Awa', 'email' => 'awa@example.test',
            'password' => bcrypt('password123'), 'email_verified_at' => now(),
        ]);
        $user->assignRole('client');

        return $user;
    }

    public function test_seuls_les_fournisseurs_configures_sont_proposes(): void
    {
        $this->getJson(self::BASE . '/providers')->assertOk()->assertExactJson(['providers' => ['google', 'apple']]);

        config(['services.apple.private_key' => null]);
        $this->getJson(self::BASE . '/providers')->assertExactJson(['providers' => ['google']]);
        $this->postJson(self::BASE . '/apple/start', ['scheme' => 'reliance'])->assertStatus(503);
    }

    public function test_un_schema_d_application_inconnu_est_refuse(): void
    {
        $this->postJson(self::BASE . '/google/start', ['scheme' => 'pirate'])->assertStatus(422);
    }

    public function test_google_demande_le_role_puis_cree_le_compte(): void
    {
        $ticket = $this->ticket('google', ['name' => 'Awa Démo']);
        $this->exchange($ticket)->assertStatus(409)->assertJson(['reason' => 'role_required']);
        $this->assertDatabaseCount('users', 0);

        $this->exchange($ticket + ['role' => 'technicien'])->assertCreated()
            ->assertJson(['created' => true, 'user' => ['name' => 'Awa Démo', 'email' => 'awa@example.test', 'phone' => null]])
            ->assertJsonMissingPath('user.password');

        $user = User::sole();
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertTrue($user->hasRole('technicien'));
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertFalse($user->verified);
        $this->assertNotNull($user->wallet);
        // Le code ne sert qu'une fois.
        $this->exchange($ticket)->assertStatus(410);
    }

    public function test_la_requete_google_porte_pkce_et_l_adresse_de_retour(): void
    {
        [$query] = $this->start('google');
        $this->fakeToken('google', $query['nonce']);
        $this->get(self::BASE . "/google/callback?code=abc&state={$query['state']}");

        $this->assertSame('https://api.example.test/api/v1/auth/social/google/callback', $query['redirect_uri']);
        Http::assertSent(fn ($request) => $query['code_challenge'] === rtrim(strtr(base64_encode(
            hash('sha256', $request['code_verifier'], true)
        ), '+/', '-_'), '='));
    }

    public function test_apple_transmet_le_nom_et_recoit_un_secret_signe(): void
    {
        $ticket = $this->ticket('apple', [], ['user' => json_encode(['name' => ['firstName' => 'Awa', 'lastName' => 'Démo']])]);
        $this->exchange($ticket + ['role' => 'client'])->assertCreated()->assertJsonPath('user.name', 'Awa Démo');

        Http::assertSent(function ($request) {
            [$header, $payload, $signature] = explode('.', $request['client_secret']);
            $raw = base64_decode(strtr($signature, '-_', '+/'));
            $integer = function (string $part) {
                $part = ltrim($part, "\0");
                $part = ord($part[0]) > 127 ? "\0$part" : $part;

                return "\x02" . chr(strlen($part)) . $part;
            };
            $body = $integer(substr($raw, 0, 32)) . $integer(substr($raw, 32));
            $public = openssl_pkey_get_details($this->appleKey)['key'];

            return strlen($raw) === 64
                && openssl_verify("$header.$payload", "\x30" . chr(strlen($body)) . $body, $public, OPENSSL_ALGO_SHA256) === 1;
        });
    }

    public function test_un_nom_absent_reste_a_completer_dans_le_profil(): void
    {
        $this->exchange($this->ticket('apple') + ['role' => 'agence'])->assertCreated()
            ->assertJsonPath('user.meta.name_missing', true);

        $user = User::sole();
        $this->actingAs($user)->putJson('/api/v1/auth/profile', [
            'name' => 'Awa Démo', 'phone' => '690000000', 'agency_name' => 'Agence Démo',
        ])->assertOk();
        $this->assertSame(['agency_name' => 'Agence Démo'], $user->fresh()->meta);
    }

    public function test_un_compte_verifie_est_rattache_sans_perdre_son_mot_de_passe(): void
    {
        $user = $this->user();
        $this->exchange($this->ticket())->assertOk()->assertJson(['created' => false, 'user' => ['id' => $user->id]]);
        $this->assertTrue(Hash::check('password123', $user->fresh()->password));

        // L'identité prime ensuite sur l'adresse, même modifiée chez le fournisseur.
        $this->exchange($this->ticket('google', ['email' => 'autre@example.test']))->assertOk()
            ->assertJsonPath('user.id', $user->id);
        $this->assertSame(1, SocialAccount::count());
    }

    public function test_un_compte_non_verifie_perd_le_mot_de_passe_pose_par_un_tiers(): void
    {
        $user = $this->user(['email_verified_at' => null]);
        $this->exchange($this->ticket())->assertOk();
        $this->assertFalse(Hash::check('password123', $user->fresh()->password));
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_la_double_authentification_reste_exigee(): void
    {
        $secret = (new Google2FA())->generateSecretKey();
        $this->user(['two_factor_enabled' => true, 'two_factor_secret' => encrypt($secret)]);
        $ticket = $this->ticket();

        $this->exchange($ticket)->assertStatus(403)->assertJson(['requires_2fa' => true]);
        $this->exchange($ticket + ['two_factor_code' => '000000'])->assertStatus(401);
        $this->assertGuest('web');
        $this->assertSame(0, SocialAccount::count());

        $this->exchange($ticket + ['two_factor_code' => (new Google2FA())->getCurrentOtp($secret)])->assertOk();
    }

    public function test_les_tentatives_sont_plafonnees(): void
    {
        $ticket = $this->ticket();
        foreach (range(1, 5) as $ignored) {
            $this->exchange($ticket)->assertStatus(409);
        }
        $this->exchange($ticket + ['role' => 'client'])->assertStatus(410);
    }

    public function test_adresse_non_certifiee_compte_desactive_et_administrateur_sont_refuses(): void
    {
        $this->exchange($this->ticket('google', ['email_verified' => false]) + ['role' => 'client'])
            ->assertStatus(403)->assertJson(['reason' => 'email_unverified']);

        $user = $this->user(['is_active' => false]);
        $this->exchange($this->ticket())->assertStatus(403)->assertJson(['reason' => 'disabled']);

        $user->forceFill(['is_active' => true])->save();
        $user->syncRoles(['admin']);
        $this->exchange($this->ticket())->assertStatus(403)->assertJson(['reason' => 'disabled']);

        $user->syncRoles(['client']);
        $user->delete();
        $this->exchange($this->ticket() + ['role' => 'client'])->assertStatus(403);
        $this->assertGuest('web');
    }

    public function test_un_code_intercepte_est_inutile_sans_le_secret(): void
    {
        $ticket = $this->ticket();
        $this->exchange(['code' => $ticket['code'], 'secret' => str_repeat('a', 64), 'role' => 'client'])->assertStatus(410);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_retours_invalides(): void
    {
        $this->assertSame(['error' => 'expired'], $this->linkOf($this->get(self::BASE . '/google/callback?state=inconnu&code=x')));

        [$query] = $this->start('google');
        $this->assertSame(['error' => 'cancelled'], $this->linkOf(
            $this->get(self::BASE . "/google/callback?state={$query['state']}&error=access_denied")
        ));

        foreach ([['nonce' => 'autre'], ['aud' => 'autre'], ['iss' => 'https://pirate.test'], ['exp' => time() - 3600]] as $claims) {
            [$query] = $this->start('google');
            $this->fakeToken('google', $query['nonce'], $claims);
            $this->assertSame(['error' => 'failed'], $this->linkOf(
                $this->get(self::BASE . "/google/callback?state={$query['state']}&code=abc")
            ));
        }
    }
}
