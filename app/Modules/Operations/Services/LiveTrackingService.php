<?php

namespace App\Modules\Operations\Services;

use App\Modules\Notification\Models\NotificationSetting;
use App\Modules\Notification\Services\FcmClient;
use App\Modules\Operations\Models\TechnicianJob;
use Illuminate\Support\Facades\Cache;

/**
 * Suivi en direct sur l'écran verrouillé du client (Live Update d'Android, Now Bar de Samsung) :
 * du départ du technicien à son arrivée. Le téléphone décompte seul les minutes ; un envoi n'a lieu
 * que si l'heure d'arrivée ou l'avancement change sensiblement.
 */
class LiveTrackingService
{
    private const ARRIVAL_DRIFT_SECONDS = 90;

    private const PROGRESS_STEP = 10;

    private const MIN_INTERVAL_SECONDS = 20;

    public function __construct(private FcmClient $fcm, private RouteService $routes)
    {
    }

    /** Changement d'étape : affiche, actualise ou retire le suivi. */
    public function statusChanged(TechnicianJob $job): void
    {
        $clientId = $this->recipient($job);
        if (!$clientId) {
            return;
        }
        if (!in_array($job->status, ['en_route', 'arrived'], true)) {
            Cache::forget($this->key($job));
            $this->fcm->sendAfterResponse($clientId, $this->message($job, ['status' => 'ended']), true, 3600);

            return;
        }
        $this->push($job, $clientId, $job->status === 'en_route' ? $this->approach($job) : null, true);
    }

    /** Nouvelle position : n'envoie que si l'estimation affichée est devenue fausse. */
    public function positionChanged(TechnicianJob $job): void
    {
        if ($job->status !== 'en_route' || !($clientId = $this->recipient($job))) {
            return;
        }
        $last = Cache::get($this->key($job));
        if ($last && time() - $last['sent_at'] < self::MIN_INTERVAL_SECONDS) {
            return;
        }
        $approach = $this->approach($job, $last);
        if (!$approach) {
            return;
        }
        $moved = !isset($last['arrival'])
            || abs($approach['arrival'] - $last['arrival']) >= self::ARRIVAL_DRIFT_SECONDS
            || abs($approach['progress'] - $last['progress']) >= self::PROGRESS_STEP;
        if ($moved) {
            $this->push($job, $clientId, $approach, false);
        }
    }

    /** @param array{arrival: int, progress: int, total: float}|null $approach */
    private function push(TechnicianJob $job, string $clientId, ?array $approach, bool $urgent): void
    {
        Cache::put($this->key($job), ($approach ?? []) + ['sent_at' => time()], now()->addHours(6));
        $this->fcm->sendAfterResponse($clientId, $this->message($job, array_filter([
            'status' => $job->status,
            'technician' => $job->technician?->name,
            'arrivalAt' => isset($approach) ? $approach['arrival'] * 1000 : null,
            'progress' => $approach['progress'] ?? null,
        ], fn ($value) => $value !== null)), $urgent, 600);
    }

    /**
     * L'avancement se rapporte au trajet entier : un itinéraire recalculé en route ne le remet pas à zéro.
     *
     * @return array{arrival: int, progress: int, total: float}|null
     */
    private function approach(TechnicianJob $job, ?array $last = null): ?array
    {
        $route = $this->routes->forJob($job, false);
        $position = Cache::get("live_position_{$job->technician_id}");
        if (!$route || !isset($position['latitude'], $position['longitude'])) {
            return null;
        }
        $left = RouteService::remaining(
            [(float) $position['latitude'], (float) $position['longitude']],
            RouteService::decode($route['polyline'])
        );

        $remaining = $route['duration_seconds'] * $left;
        $total = max($last['total'] ?? 0, $remaining, 1);

        return [
            'arrival' => time() + (int) round($remaining),
            'progress' => max($last['progress'] ?? 0, (int) round((1 - $remaining / $total) * 100)),
            'total' => $total,
        ];
    }

    private function recipient(TechnicianJob $job): ?string
    {
        $clientId = $job->request?->client_id;
        if (!$clientId || !$this->fcm->reaches($clientId)) {
            return null;
        }
        $refused = NotificationSetting::where('user_id', $clientId)
            ->where('channel', 'push')->where('enabled', false)->exists();

        return $refused ? null : $clientId;
    }

    /** @return array<string, string> */
    private function message(TechnicianJob $job, array $state): array
    {
        return ['live' => json_encode(['requestId' => $job->request_id] + $state, JSON_UNESCAPED_UNICODE)];
    }

    private function key(TechnicianJob $job): string
    {
        return "live_tracking_{$job->id}";
    }
}
