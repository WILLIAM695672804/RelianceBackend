<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Application mobile : une seule connexion suffit. Le cookie « se souvenir de moi » rétablit la
 * session expirée et se renouvelle à chaque usage.
 */
class RememberMeTest extends TestCase
{
    use RefreshDatabase;

    /** Origine déclarée dans SANCTUM_STATEFUL_DOMAINS. */
    private const HEADERS = ['Referer' => 'http://127.0.0.1:5173'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        User::forceCreate([
            'name' => 'Mobile', 'email' => 'mobile@test.com',
            'password' => bcrypt('password123'), 'email_verified_at' => now(),
        ]);
    }

    private function recallerName(): string
    {
        return Auth::guard('web')->getRecallerName();
    }

    /** Requête « à froid » : aucun utilisateur gardé en mémoire d'une requête à l'autre. */
    private function fresh(): static
    {
        Auth::forgetGuards();
        $this->app['cookie']->flushQueuedCookies();
        // La session en mémoire survit d'une requête à l'autre dans un même test : on la vide.
        $this->app['session']->driver()->flush();
        $this->flushHeaders();
        $this->defaultCookies = [];
        // Les requêtes JSON de test n'envoient les cookies qu'avec withCredentials().
        $this->withCredentials();

        return $this;
    }

    private function login(array $extra = [])
    {
        return $this->postJson('/api/v1/auth/login', [
            'email' => 'mobile@test.com', 'password' => 'password123', ...$extra,
        ], self::HEADERS)->assertOk();
    }

    public function test_sans_remember_aucun_cookie_de_rappel_n_est_pose(): void
    {
        $this->assertNull($this->login()->getCookie($this->recallerName()));
    }

    public function test_la_session_expiree_est_retablie_et_le_rappel_renouvele(): void
    {
        $login = $this->login(['remember' => true]);
        $cookie = collect($login->headers->getCookies())->first(fn ($c) => $c->getName() === $this->recallerName());
        $this->assertNotNull($cookie, 'La connexion mobile aurait dû poser le cookie de rappel.');
        $this->assertGreaterThan(now()->addDays(399)->timestamp, $cookie->getExpiresTime());
        $recaller = $login->getCookie($this->recallerName())->getValue();

        // Session expirée : seul le cookie de rappel accompagne la requête.
        $me = $this->fresh()->withCookie($this->recallerName(), $recaller)->getJson('/api/v1/auth/me', self::HEADERS);

        $me->assertOk()->assertJsonPath('user.email', 'mobile@test.com');
        $renewed = collect($me->headers->getCookies())->first(fn ($c) => $c->getName() === $this->recallerName());
        $this->assertNotNull($renewed, 'Le cookie de rappel aurait dû être réémis.');
        $this->assertGreaterThan(now()->addDays(399)->timestamp, $renewed->getExpiresTime());
        $this->assertNotNull($me->getCookie(config('session.cookie')), 'Une session neuve aurait dû être ouverte.');
    }

    public function test_une_session_vivante_ne_reemet_pas_le_rappel(): void
    {
        $login = $this->login(['remember' => true]);
        $session = $login->getCookie(config('session.cookie'))->getValue();

        $me = $this->fresh()->withCookie(config('session.cookie'), $session)->getJson('/api/v1/auth/me', self::HEADERS);

        $me->assertOk();
        $this->assertNull($me->getCookie($this->recallerName()));
    }

    public function test_la_deconnexion_revoque_le_rappel(): void
    {
        $login = $this->login(['remember' => true]);
        $recaller = $login->getCookie($this->recallerName())->getValue();
        $session = $login->getCookie(config('session.cookie'))->getValue();

        $this->fresh()->withCookie(config('session.cookie'), $session)
            ->postJson('/api/v1/auth/logout', [], self::HEADERS)->assertOk();

        $this->fresh()->withCookie($this->recallerName(), $recaller)
            ->getJson('/api/v1/auth/me', self::HEADERS)->assertUnauthorized();
    }
}
