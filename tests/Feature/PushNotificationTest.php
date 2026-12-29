<?php

namespace Tests\Feature;

use App\Modules\Matching\Models\Proposal;
use App\Modules\Notification\Models\PushToken;
use App\Modules\Notification\Services\NotificationService;
use App\Modules\Operations\Models\TechnicianJob;
use App\Modules\Operations\Services\RouteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsWorld;
use Tests\TestCase;

/** Alertes Firebase et suivi en direct ; Google et OSRM sont simulés. */
class PushNotificationTest extends TestCase
{
    use RefreshDatabase, BuildsWorld;

    private $client;
    private $tech;
    private TechnicianJob $job;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->client = $this->makeUser('client');
        $this->tech = $this->makeUser('technicien');
        $demande = $this->makeRequestFor($this->client);
        $demande->address->update(['meta' => ['latitude' => 4.0, 'longitude' => 9.02]]);
        Proposal::forceCreate([
            'request_id' => $demande->id, 'technician_id' => $this->tech->id,
            'price' => 15000, 'status' => 'accepted', 'expires_at' => now()->addDay(),
        ]);
        $this->job = TechnicianJob::create(['request_id' => $demande->id, 'technician_id' => $this->tech->id, 'status' => 'pending']);

        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        config([
            'services.fcm.credentials' => base64_encode(json_encode([
                'project_id' => 'essai', 'client_email' => 'serveur@essai.test', 'private_key' => $pem,
            ])),
            'services.osrm.url' => 'http://osrm.test',
            'services.osrm.duration_factor' => 1,
        ]);
    }

    private function google(int $status = 200, array $body = []): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'jeton']),
            'fcm.googleapis.com/*' => Http::response($body, $status),
            // De (4.0, 9.0) à (4.0, 9.02), en ligne droite, en 600 s.
            'osrm.test/*' => Http::response(['routes' => [['geometry' => '_glW_y|u@?_|B', 'distance' => 2200, 'duration' => 600]]]),
        ]);
    }

    private function phone($user, string $token = 'telephone'): void
    {
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/push-tokens', ['token' => $token, 'provider' => 'fcm', 'device_type' => 'android'])
            ->assertSuccessful();
    }

    private function sent(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'fcm.googleapis.com'))
            ->map(fn ($pair) => $pair[0]->data()['message'])->values()->all();
    }

    private function step(string $status): void
    {
        $this->actingAs($this->tech, 'sanctum')
            ->patchJson("/api/v1/jobs/{$this->job->id}/status", ['status' => $status])->assertSuccessful();
    }

    private function position(float $longitude): void
    {
        $this->actingAs($this->tech, 'sanctum')
            ->postJson('/api/v1/position/update', ['latitude' => 4.0, 'longitude' => $longitude])->assertOk();
    }

    public function test_un_changement_d_etape_alerte_le_telephone_du_client(): void
    {
        $this->google();
        $this->phone($this->client);
        $this->step('en_route');

        [$alert] = array_values(array_filter($this->sent(), fn ($m) => isset($m['data']['title'])));
        $this->assertSame('telephone', $alert['token']);
        $this->assertSame('missions', $alert['data']['channelId']);
        $this->assertSame($this->job->request_id, json_decode($alert['data']['body'], true)['request_id']);
    }

    public function test_le_suivi_en_direct_commence_au_depart_et_finit_apres_l_arrivee(): void
    {
        $this->google();
        $this->phone($this->client);
        $this->position(9.0);
        $this->step('en_route');
        $this->step('arrived');
        $this->actingAs($this->tech, 'sanctum')->patchJson("/api/v1/jobs/{$this->job->id}/status", ['status' => 'cancelled'])->assertSuccessful();

        $live = array_values(array_map(fn ($m) => json_decode($m['data']['live'], true),
            array_filter($this->sent(), fn ($m) => isset($m['data']['live']))));
        $this->assertSame(['en_route', 'arrived', 'ended'], array_column($live, 'status'));
        $this->assertEqualsWithDelta((time() + 600) * 1000, $live[0]['arrivalAt'], 5000);
        $this->assertSame(0, $live[0]['progress']);
    }

    public function test_une_position_n_est_envoyee_que_si_l_estimation_change(): void
    {
        $this->google();
        $this->phone($this->client);
        $this->position(9.0);
        $this->step('en_route');
        $before = count($this->sent());

        $this->position(9.004);
        $this->assertCount($before, $this->sent(), 'Moins de vingt secondes après le précédent.');

        cache()->forever("live_tracking_{$this->job->id}", ['arrival' => time() + 480, 'progress' => 20, 'total' => 600, 'sent_at' => time() - 60]);
        $this->position(9.004);
        $this->assertCount($before, $this->sent(), 'Estimation inchangée.');

        $this->position(9.01);
        $this->assertCount($before + 1, $this->sent());
        $this->assertSame(50, json_decode($this->sent()[$before]['data']['live'], true)['progress']);
        $this->assertSame('NORMAL', $this->sent()[$before]['android']['priority']);
    }

    public function test_un_itineraire_recalcule_ne_fait_pas_reculer_l_avancement(): void
    {
        $this->google();
        $this->phone($this->client);
        $this->position(9.0);
        $this->step('en_route');
        $key = "live_tracking_{$this->job->id}";
        // Aux trois quarts d'un trajet de quarante minutes, un détour impose un nouvel itinéraire de dix minutes.
        cache()->forever($key, ['arrival' => time() + 60, 'progress' => 70, 'total' => 2400, 'sent_at' => time() - 60]);
        $this->position(9.0);

        $this->assertSame(75, cache()->get($key)['progress']);
    }

    public function test_les_alertes_refusees_ne_partent_pas(): void
    {
        $this->google();
        $this->phone($this->client);
        \App\Modules\Notification\Models\NotificationSetting::create(['user_id' => $this->client->id, 'channel' => 'push', 'enabled' => false]);
        $this->step('en_route');

        $this->assertSame([], $this->sent());
    }

    public function test_un_telephone_change_de_titulaire(): void
    {
        $this->phone($this->client);
        $this->phone($this->tech);

        $this->assertSame([$this->tech->id], PushToken::where('token', 'telephone')->pluck('user_id')->all());
    }

    public function test_un_jeton_perime_est_oublie(): void
    {
        $this->google(404, ['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]]);
        $this->phone($this->client);
        $this->step('en_route');

        $this->assertSame(0, PushToken::count());
    }

    public function test_sans_firebase_rien_n_est_envoye(): void
    {
        config(['services.fcm.credentials' => null]);
        $this->google();
        $this->phone($this->client);
        app(NotificationService::class)->send($this->client->id, 'Titre', 'Texte', [], ['in_app', 'push']);

        $this->assertSame([], $this->sent());
    }

    public function test_la_part_restante_suit_le_trace(): void
    {
        $path = [[4.0, 9.0], [4.0, 9.01], [4.0, 9.02]];

        $this->assertEqualsWithDelta(0.25, RouteService::remaining([4.0001, 9.015], $path), 0.01);
    }
}
