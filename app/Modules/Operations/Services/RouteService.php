<?php

namespace App\Modules\Operations\Services;

use App\Modules\Operations\Models\TechnicianJob;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Itinéraire du technicien vers le lieu d'intervention, sans prise en compte du trafic.
 *
 * Moteur : OSRM (auto-hébergé, gratuit) si son adresse est renseignée, sinon Google Routes si une clé
 * l'est. Le calcul n'a lieu qu'au départ, puis lorsque le technicien s'écarte du tracé ; Google, facturé
 * au-delà de son quota, est en outre plafonné par mission et par jour. Entre deux calculs, l'application
 * déduit l'heure d'arrivée de la position reçue.
 */
class RouteService
{
    private const GOOGLE_ENDPOINT = 'https://routes.googleapis.com/directions/v2:computeRoutes';

    /** Écart au tracé, en mètres, au-delà duquel l'itinéraire est recalculé. */
    private const OFF_ROUTE_METERS = 150;

    /** Délai minimal entre deux calculs d'une même mission, en secondes. */
    private const MIN_INTERVAL = ['osrm' => 15, 'google' => 60];

    private const GOOGLE_MAX_PER_JOB = 6;

    private const TTL_HOURS = 6;

    /**
     * @param bool $onGoogleMap l'appelant affiche Google Maps, seule carte admise pour un tracé de Google
     * @return array{provider: string, polyline: string, distance_meters: int, duration_seconds: int, computed_at: string}|null
     */
    public function forJob(TechnicianJob $job, bool $onGoogleMap): ?array
    {
        $provider = $this->provider($onGoogleMap);
        if (!$provider || $job->status !== 'en_route') {
            return null;
        }

        $cacheKey = "job_route_{$provider}_{$job->id}";
        $route = Cache::get($cacheKey);
        $position = Cache::get("live_position_{$job->technician_id}");
        $destination = $job->request?->address?->meta;
        if (!isset($position['latitude'], $position['longitude'], $destination['latitude'], $destination['longitude'])) {
            return $route;
        }

        $origin = [(float) $position['latitude'], (float) $position['longitude']];
        if ($route && self::distanceToPath($origin, self::decode($route['polyline'])) <= self::OFF_ROUTE_METERS) {
            return $route;
        }
        if (!$this->mayCompute($provider, $job->id)) {
            return $route;
        }

        $target = [(float) $destination['latitude'], (float) $destination['longitude']];
        $computed = $provider === 'osrm' ? $this->osrm($origin, $target) : $this->google($origin, $target);
        if (!$computed) {
            return $route;
        }
        $computed = ['provider' => $provider] + $computed + ['computed_at' => now()->toIso8601String()];
        Cache::put($cacheKey, $computed, now()->addHours(self::TTL_HOURS));

        return $computed;
    }

    private function provider(bool $onGoogleMap): ?string
    {
        if (filled(config('services.osrm.url'))) {
            return 'osrm';
        }

        return $onGoogleMap && filled(config('services.google_maps.server_key')) ? 'google' : null;
    }

    /** Réserve un calcul ; `add` et `increment` sont atomiques, deux requêtes simultanées n'en font qu'un. */
    private function mayCompute(string $provider, string $jobId): bool
    {
        $attempt = fn () => Cache::add("job_route_attempt_{$provider}_{$jobId}", true, self::MIN_INTERVAL[$provider]);
        if ($provider === 'osrm') {
            return $attempt();
        }

        $dayKey = 'google_routes_' . now()->format('Y-m-d');
        $jobKey = "job_route_count_{$jobId}";
        $limit = (int) config('services.google_maps.routes_daily_limit');
        if ((int) Cache::get($dayKey, 0) >= $limit || (int) Cache::get($jobKey, 0) >= self::GOOGLE_MAX_PER_JOB) {
            return false;
        }
        if (!$attempt()) {
            return false;
        }

        Cache::add($jobKey, 0, now()->addDay());
        Cache::increment($jobKey);
        Cache::add($dayKey, 0, now()->addDays(2));

        return Cache::increment($dayKey) <= $limit;
    }

    private function osrm(array $origin, array $destination): ?array
    {
        // OSRM attend la longitude d'abord.
        $path = implode(';', array_map(fn (array $p) => sprintf('%.6F,%.6F', $p[1], $p[0]), [$origin, $destination]));
        $response = $this->send('OSRM', fn () => Http::timeout(5)->get(
            rtrim(config('services.osrm.url'), '/') . "/route/v1/driving/{$path}",
            ['overview' => 'full', 'geometries' => 'polyline', 'generate_hints' => 'false'],
        ));

        $route = $this->result($response, 'geometry', 'distance', 'duration');
        if ($route) {
            $route['duration_seconds'] = (int) round($route['duration_seconds'] * (float) config('services.osrm.duration_factor'));
        }

        return $route;
    }

    private function google(array $origin, array $destination): ?array
    {
        $point = fn (array $p) => ['location' => ['latLng' => ['latitude' => $p[0], 'longitude' => $p[1]]]];
        $response = $this->send('Google', fn () => Http::timeout(8)
            ->withHeaders([
                'X-Goog-Api-Key' => config('services.google_maps.server_key'),
                // Les champs demandés déterminent le tarif : n'en ajouter aucun sans vérification.
                'X-Goog-FieldMask' => 'routes.duration,routes.distanceMeters,routes.polyline.encodedPolyline',
            ])
            ->post(self::GOOGLE_ENDPOINT, [
                'origin' => $point($origin),
                'destination' => $point($destination),
                'travelMode' => 'DRIVE',
                'routingPreference' => 'TRAFFIC_UNAWARE',
            ]));

        return $this->result($response, 'polyline.encodedPolyline', 'distanceMeters', 'duration');
    }

    private function send(string $name, \Closure $call): ?Response
    {
        try {
            $response = $call();
        } catch (\Throwable $e) {
            Log::warning("Itinéraire {$name} injoignable", ['error' => $e::class]);

            return null;
        }
        if (!$response->successful()) {
            Log::warning("Itinéraire {$name} refusé", [
                'status' => $response->status(), 'reason' => $response->json('code') ?? $response->json('error.status'),
            ]);

            return null;
        }

        return $response;
    }

    private function result(?Response $response, string $polyline, string $distance, string $duration): ?array
    {
        $encoded = $response?->json("routes.0.{$polyline}");

        return $encoded ? [
            'polyline' => $encoded,
            'distance_meters' => (int) $response->json("routes.0.{$distance}", 0),
            'duration_seconds' => (int) $response->json("routes.0.{$duration}", 0),
        ] : null;
    }

    /** Décode une polyligne au format Google, qu'emploie aussi OSRM (précision 1e-5). @return array<int, array{0: float, 1: float}> */
    public static function decode(string $encoded): array
    {
        $points = [];
        $values = [0, 0];
        $index = 0;
        $length = strlen($encoded);
        while ($index < $length) {
            foreach ([0, 1] as $axis) {
                $shift = $result = 0;
                do {
                    if ($index >= $length) {
                        return $points;
                    }
                    $byte = ord($encoded[$index++]) - 63;
                    $result |= ($byte & 0x1F) << $shift;
                    $shift += 5;
                } while ($byte >= 0x20);
                $values[$axis] += ($result & 1) ? ~($result >> 1) : ($result >> 1);
            }
            $points[] = [$values[0] / 1e5, $values[1] / 1e5];
        }

        return $points;
    }

    /** Part du trajet restant à parcourir, de 0 à 1, depuis le point du tracé le plus proche. */
    public static function remaining(array $point, array $path): float
    {
        $scaleY = 111320.0;
        $scaleX = $scaleY * cos(deg2rad($point[0]));
        $local = array_map(fn ($p) => [($p[1] - $point[1]) * $scaleX, ($p[0] - $point[0]) * $scaleY], $path);
        $total = $travelled = 0.0;
        $best = INF;
        for ($i = 1; $i < count($local); $i++) {
            [$ax, $ay] = $local[$i - 1];
            [$dx, $dy] = [$local[$i][0] - $ax, $local[$i][1] - $ay];
            $length = hypot($dx, $dy);
            $t = $length > 0 ? max(0, min(1, -($ax * $dx + $ay * $dy) / $length ** 2)) : 0;
            $distance = hypot($ax + $t * $dx, $ay + $t * $dy);
            if ($distance < $best) {
                $best = $distance;
                $travelled = $total + $t * $length;
            }
            $total += $length;
        }

        return $total > 0 ? 1 - $travelled / $total : 0.0;
    }

    /** Distance, en mètres, d'un point au segment le plus proche (projection locale plane). */
    public static function distanceToPath(array $point, array $path): float
    {
        $scaleY = 111320.0;
        $scaleX = $scaleY * cos(deg2rad($point[0]));
        $local = array_map(fn ($p) => [($p[1] - $point[1]) * $scaleX, ($p[0] - $point[0]) * $scaleY], $path);
        $best = $local ? hypot(...$local[0]) : INF;
        for ($i = 1; $i < count($local); $i++) {
            [$ax, $ay] = $local[$i - 1];
            [$dx, $dy] = [$local[$i][0] - $ax, $local[$i][1] - $ay];
            $square = $dx ** 2 + $dy ** 2;
            $t = $square > 0 ? max(0, min(1, -($ax * $dx + $ay * $dy) / $square)) : 0;
            $best = min($best, hypot($ax + $t * $dx, $ay + $t * $dy));
        }

        return $best;
    }
}
