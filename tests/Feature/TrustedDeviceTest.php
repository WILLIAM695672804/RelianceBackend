<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\TrustedDevice;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\TrustedDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\BuildsWorld;
use Tests\TestCase;

/** Le code 2FA n'est demandé qu'à la première connexion depuis un appareil. */
class TrustedDeviceTest extends TestCase
{
    use RefreshDatabase, BuildsWorld;

    private const HEADERS = ['Referer' => 'http://127.0.0.1:5173'];

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seedRoles();
        $this->secret = (new Google2FA())->generateSecretKey();
    }

    private function compte(): User
    {
        return $this->makeUser('client', ['two_factor_enabled' => true, 'two_factor_secret' => encrypt($this->secret)]);
    }

    private function code(): string
    {
        return (new Google2FA())->getCurrentOtp($this->secret);
    }

    private function login(User $user, array $extra = [])
    {
        Auth::forgetGuards();
        $this->app['cookie']->flushQueuedCookies();
        $this->app['session']->driver()->flush();

        return $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'Passw0rd!123', ...$extra], self::HEADERS);
    }

    public function test_le_mobile_ne_redonne_pas_son_code(): void
    {
        $user = $this->compte();
        $this->login($user)->assertForbidden()->assertJsonPath('requires_2fa', true);

        $token = $this->login($user, ['code' => $this->code(), 'wants_device_token' => true])->assertOk()->json('device_token');
        $this->assertSame(64, strlen($token));
        $this->assertDatabaseMissing('trusted_devices', ['token_hash' => $token]);

        $this->login($user, ['device_token' => $token])->assertOk();
        // Le mot de passe reste exigé, et un autre appareil doit fournir le code.
        $this->login($user, ['device_token' => $token, 'password' => 'faux'])->assertUnauthorized();
        $this->login($user)->assertForbidden();
    }

    public function test_le_site_emploie_un_cookie_inaccessible_aux_scripts(): void
    {
        $user = $this->compte();
        $reponse = $this->login($user, ['code' => $this->code()])->assertOk()->assertJsonMissingPath('device_token');

        $nom = TrustedDeviceService::cookieName($user);
        $brut = collect($reponse->headers->getCookies())->first(fn ($c) => $c->getName() === $nom);
        $this->assertTrue($brut->isHttpOnly());

        $this->withCredentials()->withUnencryptedCookie($nom, $brut->getValue());
        $this->login($user)->assertOk();
    }

    public function test_un_jeton_ne_vaut_que_pour_son_compte_et_sa_duree(): void
    {
        $user = $this->compte();
        $autre = $this->compte();
        $token = $this->login($user, ['code' => $this->code(), 'wants_device_token' => true])->json('device_token');

        $this->login($autre, ['device_token' => $token])->assertForbidden();
        TrustedDevice::query()->update(['expires_at' => now()->subMinute()]);
        $this->login($user, ['device_token' => $token])->assertForbidden();
    }

    public function test_l_appareil_qui_active_la_2fa_est_reconnu(): void
    {
        $user = $this->makeUser('client', ['two_factor_secret' => encrypt($this->secret)]);
        $token = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/enable', ['code' => $this->code(), 'wants_device_token' => true])->assertOk()->json('device_token');

        $this->login($user, ['device_token' => $token])->assertOk();
    }

    public function test_changer_de_mot_de_passe_ou_desactiver_la_2fa_oublie_les_appareils(): void
    {
        $user = $this->compte();
        $service = app(TrustedDeviceService::class);
        $service->trust($user, request());
        $this->actingAs($user, 'sanctum')->putJson('/api/v1/auth/profile/password', [
            'current_password' => 'Passw0rd!123', 'new_password' => 'Nouveau!123', 'new_password_confirmation' => 'Nouveau!123',
        ])->assertOk();
        $this->assertSame(0, TrustedDevice::count());

        $service->trust($user, request());
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/auth/2fa/disable', ['code' => $this->code()])->assertOk();
        $this->assertSame(0, TrustedDevice::count());
    }
}
