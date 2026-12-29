<?php

namespace App\Modules\Operations\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Modules\Finance\Services\TravelFeeService;
use App\Modules\Operations\Services\CancellationService;
use App\Modules\Operations\Models\TechnicianJob;
use App\Modules\Operations\Requests\UpdateJobStatusRequest;
use App\Modules\Operations\Resources\JobResource;

class JobController extends Controller
{
    /**
     * Lister les jobs du technicien connecté.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $status = $request->query('status');

        $query = TechnicianJob::where('technician_id', $user->id)
            ->with(['request', 'appointment']);

        if ($status) {
            $query->where('status', $status);
        }

        $jobs = $query->orderBy('created_at', 'desc')->paginate(15);

        return JobResource::collection($jobs);
    }

    /**
     * Créer un job à partir d'un appointment.
     */
    public function store(Request $request)
    {
        $request->validate([
            'request_id'     => 'required|uuid|exists:client_requests,id',
            'appointment_id' => 'nullable|uuid|exists:appointments,id',
        ]);

        $user = $request->user();

        $mandated = \App\Modules\Matching\Models\Proposal::where('request_id', $request->request_id)
            ->where('technician_id', $user->id)
            ->where('status', 'accepted')
            ->exists();
        if (!$mandated) {
            return response()->json(['message' => 'Vous n\'êtes pas mandaté sur cette demande.'], 403);
        }

        // Idempotence : une seule intervention active par demande et par technicien.
        $existing = TechnicianJob::where('request_id', $request->request_id)
            ->where('technician_id', $user->id)
            ->whereNotIn('status', ['cancelled'])
            ->first();
        if ($existing) {
            return new JobResource($existing->load(['request', 'appointment']));
        }

        $job = TechnicianJob::create([
            'request_id'     => $request->request_id,
            'technician_id'  => $user->id,
            'appointment_id' => $request->appointment_id,
            'status'         => 'pending',
        ]);

        return new JobResource($job->load(['request', 'appointment']));
    }

    /**
     * Voir un job.
     */
    public function show(string $id)
    {
        $job = TechnicianJob::with(['request', 'technician', 'appointment'])->findOrFail($id);
        return new JobResource($job);
    }

    /**
     * Mettre à jour le statut d'un job (workflow de suivi).
     */
    public function updateStatus(UpdateJobStatusRequest $request, string $id)
    {
        $job = TechnicianJob::findOrFail($id);
        $user = $request->user();

        if ($job->technician_id !== $user->id) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        $validated = $request->validated();
        $previousStatus = $job->status;

        // Les travaux ne commencent qu'une fois le devis accepté et son montant bloqué (ou réglé).
        if (in_array($validated['status'], ['in_progress', 'completed'], true)
            && !in_array($previousStatus, ['in_progress', 'completed'], true)
            && !in_array($job->request?->settlement()['status'] ?? null, ['held', 'paid'], true)) {
            return response()->json([
                'message' => 'Le client doit d\'abord accepter votre devis et en bloquer le montant : les travaux ne peuvent pas commencer.',
                'code'    => 'payment_not_secured',
            ], 422);
        }

        $updates = ['status' => $validated['status']];

        if ($validated['status'] === 'in_progress' && !$job->started_at) {
            $updates['started_at'] = now();
        }

        if ($validated['status'] === 'completed') {
            $updates['completed_at'] = now();
            $updates['completion_notes'] = $validated['completion_notes'] ?? null;
        }

        if (isset($validated['phases'])) {
            $updates['phases'] = $validated['phases'];
        }

        $starting = in_array($validated['status'], ['in_progress', 'completed'], true);
        $cancelling = $validated['status'] === 'cancelled' && !in_array($previousStatus, ['completed', 'cancelled'], true);
        $disagreement = $cancelling && CancellationService::isDisagreement($job, $previousStatus);
        DB::transaction(function () use ($job, $updates, $starting, $cancelling, $disagreement) {
            $job->update($updates);
            if ($starting && $job->request) {
                app(TravelFeeService::class)->settle($job->request, true);
            } elseif ($cancelling && $job->request) {
                app(CancellationService::class)->close($job->request, $disagreement);
            }
        });

        // Un désaccord sur le prix n'est pas un manquement du technicien.
        if (!$disagreement) {
            // Détection automatique des manquements (retard, annulation) : ne doit jamais bloquer la mise à jour.
            try {
                app(\App\Modules\Governance\Services\SlaDetectionService::class)->onJobStatusChanged($job->fresh(['appointment']), $previousStatus, $validated['status']);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Détection SLA échouée', ['job_id' => $job->id, 'erreur' => $e->getMessage()]);
            }
        }

        // La demande suit la mission : sans cela, le client ne peut jamais déposer d'avis
        // (ReviewController exige une demande « completed »).
        if ($validated['status'] === 'completed') {
            $job->request?->update(['status' => 'completed']);
        }

        if ($job->request?->client_id) {
            app(\App\Modules\Notification\Services\NotificationService::class)
                ->notifyJobStatus($job->request->client_id, $validated['status'], $job->request_id);
        }

        event(new \App\Events\JobStatusChanged($job->fresh()));
        app(\App\Modules\Operations\Services\LiveTrackingService::class)->statusChanged($job->fresh());

        return new JobResource($job->load(['request', 'appointment']));
    }

    /**
     * Mettre à jour les phases d'un job (suivi d'avancement pour le client).
     */
    public function updatePhases(Request $request, string $id)
    {
        $request->validate([
            'phases'          => 'required|array|min:1',
            'phases.*.title'  => 'required|string',
            'phases.*.status' => 'required|in:pending,in_progress,completed',
            'phases.*.notes'  => 'nullable|string',
        ]);

        $job = TechnicianJob::findOrFail($id);
        $user = $request->user();

        if ($job->technician_id !== $user->id) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        $job->update(['phases' => $request->phases]);

        event(new \App\Events\PhasesUpdated($job->fresh()));

        return new JobResource($job);
    }

    /**
     * Voir le suivi d'un job (accessible par le client de la requête).
     */
    public function tracking(Request $request, string $id)
    {
        $job = TechnicianJob::with(['request', 'technician', 'appointment'])->findOrFail($id);
        $user = $request->user();

        // Le client de la requête ou le technicien peuvent voir le suivi
        if ($job->request->client_id !== $user->id && $job->technician_id !== $user->id) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'job_id'     => $job->id,
                'request_id' => $job->request_id,
                'status'     => $job->status,
                'phases'     => $job->phases,
                'route'      => $job->route,
                'estimated_travel_seconds' => $job->estimated_travel_seconds,
                'started_at'    => $job->started_at,
                'completed_at'  => $job->completed_at,
                'technician' => [
                    'id'   => $job->technician->id,
                    'name' => $job->technician->name,
                ],
            ],
        ]);
    }

    /** Itinéraire du technicien en route ; `data` est nul s'il est indisponible. */
    public function route(Request $request, string $id, \App\Modules\Operations\Services\RouteService $routes)
    {
        $job = TechnicianJob::with('request.address')->findOrFail($id);
        if (!in_array($request->user()->id, [$job->request->client_id, $job->technician_id], true)) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        return response()->json(['status' => 'success', 'data' => $routes->forJob($job, $request->query('map') === 'google')]);
    }
}
