<?php

namespace App\Modules\Matching\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Matching\Models\ClientRequest;
use App\Modules\Matching\Requests\StoreClientRequestRequest;
use App\Modules\Matching\Resources\ClientRequestResource;
use App\Modules\Matching\Services\RequestAnalysisService;
use App\Modules\Matching\Services\MatchingService;
use App\Modules\Profile\Models\Location;
use App\Modules\Profile\Models\Skill;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Modules\Operations\Models\TechnicianJob;
use App\Modules\Operations\Services\CancellationService;

class ClientRequestController extends Controller
{
    public function store(StoreClientRequestRequest $request)
    {
        $validated = $request->validated();
        $user = $request->user();

        return DB::transaction(function () use ($validated, $user, $request) {
            // Resolve or create address
            $addressId = $validated['address_id'] ?? null;

            if (!$addressId && isset($validated['latitude'], $validated['longitude'])) {
                $location = Location::create([
                    'user_id' => $user->id,
                    'label'   => $validated['address_label'] ?? 'Adresse de la demande',
                    'city'    => $validated['city'] ?? null,
                    'address' => $validated['address_label'] ?? null,
                ]);

                DB::statement(
                    "UPDATE locations SET geom = ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography WHERE id = ?",
                    [$validated['longitude'], $validated['latitude'], $location->id]
                );

                $location->meta = [
                    'latitude'  => $validated['latitude'],
                    'longitude' => $validated['longitude'],
                ];
                $location->save();

                $addressId = $location->id;
            }

            // Resolve category
            $categoryId = null;
            if (isset($validated['category_slug'])) {
                $skill      = Skill::where('slug', $validated['category_slug'])->first();
                $categoryId = $skill?->id;
            }

            // Handle photo uploads
            $photoPaths = [];
            if ($request->hasFile('photos')) {
                foreach ($request->file('photos') as $photo) {
                    $photoPaths[] = $photo->store('requests/photos', 'public');
                }
            }

            // Create the request
            $clientRequest = ClientRequest::create([
                'client_id'         => $user->id,
                'title'             => $validated['title'],
                'description'       => $validated['description'],
                'address_id'        => $addressId,
                'detected_category' => $categoryId,
                'status'            => 'new',
                'photos'            => $photoPaths,
            ]);

            // Auto-analyze
            $analysisService = new RequestAnalysisService();
            $analysisService->analyze($clientRequest);

            $clientRequest->load(['analysis', 'category', 'address']);

            event(new \App\Events\Admin\NewRequestCreated($clientRequest));

            return response()->json([
                'status'  => 'success',
                'message' => 'Demande créée et analysée',
                'data'    => new ClientRequestResource($clientRequest),
            ], 201);
        });
    }

    public function index(Request $request)
    {
        $requests = ClientRequest::where('client_id', $request->user()->id)
            ->with(['analysis', 'category', 'address', 'acceptedProposal.technician'])
            ->withCount('proposals')
            ->orderBy('created_at', 'desc')
            ->paginate(15);

        return ClientRequestResource::collection($requests);
    }

    public function show(Request $request, string $id)
    {
        $clientRequest = ClientRequest::where('client_id', $request->user()->id)
            ->with(['analysis', 'category', 'address', 'proposals.technician', 'acceptedProposal.technician'])
            ->findOrFail($id);

        return response()->json([
            'status' => 'success',
            'data'   => new ClientRequestResource($clientRequest),
        ]);
    }

    /**
     * Annulation par le client, tant que les travaux n'ont pas commencé. Le transport reste dû au
     * technicien qui s'est déplacé ; le montant du devis est toujours rendu.
     */
    public function cancel(Request $request, string $id, CancellationService $cancellation)
    {
        $validated = $request->validate(['reason' => 'nullable|string|max:500']);
        $clientRequest = ClientRequest::where('client_id', $request->user()->id)->findOrFail($id);

        [$error, $job, $payTravel] = DB::transaction(function () use ($clientRequest, $cancellation, $validated) {
            $locked = ClientRequest::whereKey($clientRequest->id)->lockForUpdate()->firstOrFail();
            $job = TechnicianJob::where('request_id', $locked->id)->where('status', '!=', 'cancelled')
                ->latest()->lockForUpdate()->first();
            if (in_array($locked->status, ['completed', 'cancelled'], true)
                || in_array($job?->status, ['in_progress', 'completed'], true)) {
                return [true, null, false];
            }
            $payTravel = CancellationService::hasTravelled($job?->status);
            $cancellation->close($locked, $payTravel);
            $job?->update(['status' => 'cancelled', 'completion_notes' => $validated['reason'] ?? null]);

            return [false, $job, $payTravel];
        });
        if ($error) {
            return response()->json(['message' => 'Les travaux ont commencé ou la demande est close : ouvrez plutôt un litige.'], 422);
        }

        if ($job) {
            event(new \App\Events\JobStatusChanged($job->fresh()));
            app(\App\Modules\Operations\Services\LiveTrackingService::class)->statusChanged($job->fresh());
        }
        $technicianId = $clientRequest->proposals()->where('status', 'accepted')->value('technician_id');
        if ($technicianId) {
            app(\App\Modules\Notification\Services\NotificationService::class)->send(
                $technicianId,
                'Mission annulée par le client',
                $payTravel ? 'Votre transport vous a été versé.' : 'Vous ne vous étiez pas encore déplacé : aucun transport n\'est dû.',
                ['type' => 'job_status', 'status' => 'cancelled', 'request_id' => $clientRequest->id],
                ['in_app', 'push']
            );
        }

        return response()->json([
            'message' => 'Demande annulée',
            'data'    => ['status' => 'cancelled', 'travel_paid' => $payTravel],
        ]);
    }

    public function match(string $id)
    {
        $clientRequest = ClientRequest::where('client_id', auth()->id())
            ->with(['address', 'category'])
            ->findOrFail($id);

        $matchingService = new MatchingService();
        $result          = $matchingService->match($clientRequest);

        // Update request status
        if (!empty($result['technicians'])) {
            $clientRequest->status = 'analyzed';
            $clientRequest->save();
        }

        return response()->json([
            'status' => 'success',
            'data'   => $result,
        ]);
    }
}
