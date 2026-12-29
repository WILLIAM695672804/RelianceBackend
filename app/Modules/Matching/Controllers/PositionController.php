<?php

namespace App\Modules\Matching\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Matching\Models\Proposal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PositionController extends Controller
{
    /**
     * POST /v1/position/update — position GPS du technicien.
     * Appelée à chaque déplacement détecté par le navigateur (watchPosition), et toutes les 30 s
     * par le cockpit même à l'arrêt : sans ce signal, la position expirait au bout de 5 minutes.
     */
    public function update(Request $request)
    {
        $request->validate([
            'latitude'  => 'required|numeric',
            'longitude' => 'required|numeric',
        ]);

        $key = "live_position_{$request->user()->id}";
        Cache::put($key, [
            'latitude'   => $request->latitude,
            'longitude'  => $request->longitude,
            'updated_at' => now()->toIso8601String(),
        ], now()->addMinutes(5));

        // Diffusion en direct au client tant que le technicien est en route, arrivé ou en intervention
        // (« arrived » manquait : la position cessait d'être diffusée à l'arrivée).
        $activeJob = \App\Modules\Operations\Models\TechnicianJob::where('technician_id', $request->user()->id)
            ->whereIn('status', ['en_route', 'arrived', 'in_progress'])
            ->first();

        if ($activeJob) {
            event(new \App\Events\TechnicianPositionUpdated(
                $activeJob->id,
                $request->latitude,
                $request->longitude
            ));
            app(\App\Modules\Operations\Services\LiveTrackingService::class)->positionChanged($activeJob);
        }

        return response()->json(['status' => 'ok']);
    }

    /**
     * Client fetches the technician's live position for their active mission.
     */
    public function getTechnicianPosition(Request $request)
    {
        $request->validate(['request_id' => 'nullable|uuid']);

        // Find the active mission for this client
        $proposal = Proposal::whereHas('request', function ($q) use ($request) {
                $q->where('client_id', $request->user()->id)
                    ->whereNotIn('status', ['completed', 'cancelled'])
                    ->when($request->query('request_id'), fn ($q, $id) => $q->where('id', $id));
            })
            ->whereIn('status', ['pending', 'accepted'])
            // Un technicien simplement sollicité ne doit pas masquer celui qui est en route.
            ->orderByRaw("CASE status WHEN 'accepted' THEN 0 ELSE 1 END")
            ->orderBy('updated_at', 'desc')
            ->first();

        if (!$proposal) {
            return response()->json(['status' => 'success', 'data' => null]);
        }

        $position = Cache::get("live_position_{$proposal->technician_id}");

        return response()->json([
            'status' => 'success',
            'data'   => $position,
        ]);
    }
}
