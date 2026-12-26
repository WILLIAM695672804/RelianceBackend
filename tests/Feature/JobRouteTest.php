<?php

namespace Tests\Feature;

use App\Modules\Operations\Models\TechnicianJob;
use App\Modules\Operations\Services\RouteService;
use App\Modules\Profile\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsWorld;
use Tests\TestCase;

/** L'itinéraire n'appelle Google qu'au départ et en cas d'écart, sous plafonds. */
class JobRouteTest extends TestCase
{
    use RefreshDatabase, BuildsWorld;

    /** Exemple de la documentation Google : (38,5 ; -120,2), (40,7 ; -120,95), (43,252 ; -126,453). */
    private const POLYLINE = '_p~iF~ps|U_ulLnnqC_mqNvxq`@';

    private $client;
    private $tech;
    private TechnicianJob $job;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.osrm.url' => null, 'services.google_maps.server_key' => 'cle-essai', 'services.google_maps.routes_daily_limit' => 300]);
        Http::fake([
            'osrm.test/*' => Http::response(['code' => 'Ok', 'routes' => [[
                'duration' => 612.4, 'distance' => 4310.7, 'geometry' => self::POLYLINE,
            ]]]),
            'routes.googleapis.com/*' => Http::response(['routes' => [[
            'duration' => '960s', 'distanceMeters' => 5200, 'polyline' => ['encodedPolyline' => self::POLYLINE],
        ]]])]);

        $this->seedRoles();
        $this->client = $this->makeUser('client');
        $this->tech = $this->makeUser('technicien');
        $demande = $this->makeRequestFor($this->client);
        $lieu = Location::create([
            'user_id' => $this->client->id, 'label' => 'Maison', 'address' => 'Bastos', 'city' => 'Yaoundé',
            'meta' => ['latitude' => '43.252', 'longitude' => '-126.453'],
        ]);
        $demande->forceFill(['address_id' => $lieu->id])->save();
        $this->job = TechnicianJob::create([
            'request_id' => $demande->id, 'technician_id' => $this->tech->id, 'status' => 'en_route',
        ]);
        $this->position(38.5, -120.2);
    }

    private function position(float $latitude, float $longitude): void
    {
        Cache::put("live_position_{$this->tech->id}", compact('latitude', 'longitude'), 3600);
    }

    private function route(string $map = 'google')
    {
        return $this->actingAs($this->client, 'sanctum')->getJson("/api/v1/jobs/{$this->job->id}/route?map={$map}");
    }

    public function test_un_seul_calcul_tant_que_le_technicien_suit_le_trace(): void
    {
        $this->route()->assertOk()->assertJsonPath('data.duration_seconds', 960)->assertJsonPath('data.distance_meters', 5200);
        $this->travel(5)->minutes();
        $this->position(39.6, -120.575); // milieu du premier segment
        $this->route()->assertOk()->assertJsonPath('data.polyline', self::POLYLINE);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['routingPreference'] === 'TRAFFIC_UNAWARE'
            && $request['origin']['location']['latLng']['latitude'] === 38.5);
    }

    public function test_un_ecart_declenche_un_calcul_apres_le_delai_minimal_dans_la_limite_par_mission(): void
    {
        $this->route();
        $this->position(39.0, -119.0);
        $this->route();
        Http::assertSentCount(1);
        for ($i = 0; $i < 10; $i++) {
            $this->travel(61)->seconds();
            $this->position(39.0, -119.0);
            $this->route()->assertOk()->assertJsonPath('data.polyline', self::POLYLINE);
        }
        Http::assertSentCount(6);
    }

    public function test_le_plafond_journalier_suspend_les_calculs(): void
    {
        config(['services.google_maps.routes_daily_limit' => 0]);
        $this->route()->assertOk()->assertJsonPath('data', null);
        Http::assertNothingSent();
    }

    public function test_aucun_appel_sans_cle_ni_hors_trajet(): void
    {
        $this->job->update(['status' => 'arrived']);
        $this->route()->assertOk()->assertJsonPath('data', null);
        $this->job->update(['status' => 'en_route']);
        config(['services.google_maps.server_key' => null]);
        $this->route()->assertOk()->assertJsonPath('data', null);
        Http::assertNothingSent();
    }

    public function test_osrm_est_prioritaire_sur_toute_carte_et_sans_plafond(): void
    {
        config(['services.osrm.url' => 'http://osrm.test', 'services.osrm.duration_factor' => 2, 'services.google_maps.routes_daily_limit' => 0]);
        $this->route('maplibre')->assertOk()->assertJsonPath('data.provider', 'osrm')
            ->assertJsonPath('data.duration_seconds', 1224)->assertJsonPath('data.distance_meters', 4310);
        Http::assertSent(fn ($request) => str_contains(
            urldecode($request->url()), '/route/v1/driving/-120.200000,38.500000;-126.453000,43.252000',
        ));
        for ($i = 0; $i < 8; $i++) {
            $this->travel(16)->seconds();
            $this->position(39.0, -119.0);
            $this->route('maplibre')->assertOk();
        }
        Http::assertSentCount(9);
    }

    public function test_le_moteur_injoignable_n_interrompt_pas_le_suivi(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['osrm.panne/*' => Http::response(['code' => 'NoRoute'], 400)]);
        config(['services.osrm.url' => 'http://osrm.panne']);
        $this->route('maplibre')->assertOk()->assertJsonPath('data', null);
    }

    public function test_google_n_est_pas_sollicite_pour_une_autre_carte(): void
    {
        $this->route('maplibre')->assertOk()->assertJsonPath('data', null);
        Http::assertNothingSent();
    }

    public function test_un_tiers_est_refuse(): void
    {
        $this->actingAs($this->makeUser('client'), 'sanctum')
            ->getJson("/api/v1/jobs/{$this->job->id}/route")->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_decode_la_polyligne_de_reference(): void
    {
        $this->assertEquals([[38.5, -120.2], [40.7, -120.95], [43.252, -126.453]], RouteService::decode(self::POLYLINE));
    }
}
