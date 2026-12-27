<?php

namespace App\Modules\Matching\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Matching\Models\ClientRequest;
use App\Modules\Matching\Models\Proposal;
use App\Modules\Notification\Services\NotificationService;
use App\Modules\Finance\Services\TravelFeeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class ProposalController extends Controller
{
    /**
     * Client selects a technician from matching results → creates a proposal.
     */
    public function selectTechnician(Request $request, string $requestId)
    {
        $request->validate([
            'technician_id' => 'required|uuid|exists:users,id',
            'price'         => 'required|numeric|min:0',
            'message'       => 'nullable|string|max:1000',
        ]);

        $clientRequest = ClientRequest::where('client_id', auth()->id())
            ->findOrFail($requestId);

        if (in_array($clientRequest->status, ['assigned', 'completed', 'cancelled'], true)) {
            return response()->json(['message' => 'Cette demande n\'accepte plus de proposition.'], 422);
        }

        $technician = \App\Modules\Auth\Models\User::role('technicien')
            ->where('verified', true)->where('is_active', true)
            ->find($request->technician_id);
        if (!$technician) {
            return response()->json(['message' => 'Technicien indisponible ou non référencé.'], 422);
        }

        // Transport figé au tarif affiché : il sera bloqué dès que le technicien acceptera.
        $travelFee = TravelFeeService::feeFor($technician, $clientRequest->detected_category);
        $missing = TravelFeeService::missing($clientRequest->client_id, $travelFee);
        if ($missing > 0) {
            return response()->json([
                'message' => 'Solde insuffisant pour le transport (' . number_format($travelFee, 0, ',', ' ')
                    . ' FCFA) : rechargez votre portefeuille d\'au moins ' . number_format($missing, 0, ',', ' ') . ' FCFA.',
                'data' => ['travel_fee' => $travelFee, 'missing' => $missing],
            ], 402);
        }

        // Une proposition en attente par technicien et par demande.
        Proposal::where('request_id', $clientRequest->id)
            ->where('technician_id', $technician->id)
            ->where('status', 'pending')
            ->update(['status' => 'rejected']);

        $proposal = Proposal::create([
            'request_id'    => $clientRequest->id,
            'technician_id' => $request->technician_id,
            'price'         => $request->price,
            'travel_fee'    => $travelFee,
            'message'       => $request->message,
            'status'        => 'pending',
            'expires_at'    => now()->addHours(24),
        ]);

        $clientRequest->status = 'quoted';
        $clientRequest->save();

        // Broadcast real-time notification to technician
        event(new \App\Events\ProposalCreated($proposal));

        app(NotificationService::class)->notifyProposal($technician->id, $clientRequest->title, $proposal->id);

        return response()->json([
            'status'  => 'success',
            'message' => 'Proposition envoyée au technicien',
            'data'    => $proposal->load('technician'),
        ], 201);
    }

    /**
     * Technician views their pending proposals.
     */
    public function technicianProposals(Request $request)
    {
        $proposals = Proposal::where('technician_id', $request->user()->id)
            ->with(['request.client', 'request.address', 'request.category'])
            ->orderBy('created_at', 'desc')
            ->paginate(15);

        return response()->json(['data' => $proposals]);
    }

    /**
     * Technician accepts a proposal.
     */
    public function accept(Request $request, string $proposalId, TravelFeeService $travel)
    {
        $proposal = Proposal::where('technician_id', $request->user()->id)
            ->where('status', 'pending')
            ->findOrFail($proposalId);

        if ($proposal->expires_at && $proposal->expires_at->isPast()) {
            return response()->json([
                'message' => 'Cette proposition a expiré.'
            ], 410);
        }

        // L'acceptation et le blocage du transport sont indissociables.
        try {
            $accepted = DB::transaction(function () use ($proposal, $travel) {
                $clientRequest = ClientRequest::whereKey($proposal->request_id)->lockForUpdate()->firstOrFail();
                if ($clientRequest->status !== 'quoted' || $proposal->fresh()->status !== 'pending') {
                    return false;
                }
                $travel->block($proposal);
                $proposal->update(['status' => 'accepted']);
                $proposal->request->update(['status' => 'assigned']);

                // Reject other pending proposals for the same request
                Proposal::where('request_id', $proposal->request_id)
                    ->where('id', '!=', $proposal->id)
                    ->where('status', 'pending')
                    ->update(['status' => 'rejected']);

                return true;
            });
        } catch (\DomainException $e) {
            app(NotificationService::class)->send(
                $proposal->request->client_id,
                'Rechargez votre portefeuille',
                'Un technicien veut accepter votre demande, mais votre solde ne couvre plus son transport ('
                    . number_format((float) $proposal->travel_fee, 0, ',', ' ') . ' FCFA).',
                ['type' => 'travel_unfunded', 'request_id' => $proposal->request_id],
                ['in_app', 'push']
            );

            return response()->json(['message' => 'Le solde du client ne couvre plus votre transport. Il vient d\'être prévenu : réessayez dans quelques minutes.'], 422);
        }
        if (!$accepted) {
            return response()->json(['message' => 'Cette demande n\'est plus disponible.'], 410);
        }

        event(new \App\Events\ProposalAccepted($proposal));

        app(NotificationService::class)->notifyProposalAccepted(
            $proposal->request->client_id,
            $request->user()->name,
            $proposal->request_id
        );

        return response()->json([
            'status'  => 'success',
            'message' => 'Proposition acceptée',
            'data'    => $proposal->load(['request', 'technician']),
        ]);
    }

    /**
     * Technician refuses a proposal.
     */
    public function refuse(Request $request, string $proposalId)
    {
        $proposal = Proposal::where('technician_id', $request->user()->id)
            ->where('status', 'pending')
            ->findOrFail($proposalId);

        $proposal->status = 'refused';
        $proposal->save();

        event(new \App\Events\ProposalRefused($proposal));

        // Le client est invité à choisir un autre professionnel.
        $proposal->request->update(['status' => 'analyzed']);
        app(NotificationService::class)->notifyProposalRefused(
            $proposal->request->client_id,
            $request->user()->name,
            $proposal->request_id
        );

        return response()->json([
            'status'  => 'success',
            'message' => 'Proposition refusée',
        ]);
    }

    /**
     * Lightweight notification check — returns cached notification if any.
     * Used as fallback when SSE is not available (e.g. php artisan serve).
     */
    public function checkNotification(Request $request)
    {
        $cacheKey = "sse_proposals_{$request->user()->id}";
        $notification = Cache::get($cacheKey);

        if ($notification) {
            Cache::forget($cacheKey);
            return response()->json(['has_new' => true, 'data' => $notification]);
        }

        return response()->json(['has_new' => false]);
    }

    /**
     * Get the active mission for the technician (accepted proposal with request details).
     */
    public function activeMission(Request $request)
    {
        $proposal = Proposal::where('technician_id', $request->user()->id)
            ->where('status', 'accepted')
            ->whereHas('request', fn ($q) => $q->where('status', '!=', 'cancelled'))
            ->with(['request.client', 'request.address', 'request.category'])
            // L'intervention commencée passe d'abord, puis les missions à démarrer, puis les terminées.
            ->orderByRaw("CASE
                WHEN EXISTS (SELECT 1 FROM technician_jobs j WHERE j.request_id = proposals.request_id
                    AND j.technician_id = proposals.technician_id AND j.status IN ('en_route', 'arrived', 'in_progress')) THEN 0
                WHEN EXISTS (SELECT 1 FROM client_requests r WHERE r.id = proposals.request_id AND r.status = 'assigned') THEN 1
                ELSE 2 END")
            ->orderBy('updated_at', 'desc')
            ->first();

        if (!$proposal) {
            return response()->json(['status' => 'success', 'data' => null]);
        }

        // Job de suivi d'intervention en cours pour cette mission (s'il existe).
        // Permet au cockpit technicien de piloter le statut sans passer par MissionDetail.
        $activeJob = \App\Modules\Operations\Models\TechnicianJob::where('request_id', $proposal->request->id)
            ->where('technician_id', $request->user()->id)
            ->whereNotIn('status', ['cancelled'])
            ->orderBy('created_at', 'desc')
            ->first();

        return response()->json([
            'status' => 'success',
            'data'   => [
                'proposal_id'  => $proposal->id,
                'price'        => $proposal->price,
                'accepted_at'  => $proposal->updated_at,
                'settlement'   => $proposal->request->settlement(),
                'travel'       => TravelFeeService::summary($proposal),
                'quote'        => $proposal->request->latestQuote(),
                'job'          => $activeJob ? [
                    'id'         => $activeJob->id,
                    'status'     => $activeJob->status,
                    'phases'     => $activeJob->phases,
                    'started_at' => $activeJob->started_at,
                ] : null,
                'request'      => [
                    'id'          => $proposal->request->id,
                    'title'       => $proposal->request->title,
                    'description' => $proposal->request->description,
                    'status'      => $proposal->request->status,
                    'photos'      => $proposal->request->photos,
                    'category'    => $proposal->request->category?->name,
                ],
                'client' => [
                    'id'     => $proposal->request->client->id,
                    'name'   => $proposal->request->client->name,
                    'phone'  => $proposal->request->client->phone,
                    'avatar' => $proposal->request->client->avatar_url,
                ],
                'address' => $proposal->request->address ? [
                    'label'     => $proposal->request->address->label,
                    'city'      => $proposal->request->address->city,
                    'address'   => $proposal->request->address->address,
                    'latitude'  => $proposal->request->address->meta['latitude'] ?? null,
                    'longitude' => $proposal->request->address->meta['longitude'] ?? null,
                ] : null,
            ],
        ]);
    }

    /**
     * Demande suivie par le client : celle de `request_id`, sinon la plus utile. Une mission attribuée
     * prime sur une intervention terminée à régler, qui prime sur une proposition sans réponse.
     */
    public function clientActiveMission(Request $request)
    {
        $request->validate(['request_id' => 'nullable|uuid']);

        $clientRequest = ClientRequest::where('client_id', $request->user()->id)
            ->when(
                $request->query('request_id'),
                fn ($q, $id) => $q->where('id', $id)->whereIn('status', ['quoted', 'assigned', 'completed']),
                fn ($q) => $q->where(fn ($q) => $q->whereIn('status', ['quoted', 'assigned'])
                    // Terminée mais non réglée : le client doit pouvoir revenir libérer le paiement.
                    ->orWhere(fn ($q) => $q->where('status', 'completed')
                        ->whereHas('quotes.invoices', fn ($q) => $q->where('status', 'unpaid')))),
            )
            ->with(['proposals' => function ($q) {
                $q->whereIn('status', ['pending', 'accepted'])
                  ->with('technician')
                  ->orderByRaw("CASE status WHEN 'accepted' THEN 0 ELSE 1 END")
                  ->orderBy('created_at', 'desc');
            }, 'address', 'category'])
            ->orderByRaw("CASE status WHEN 'assigned' THEN 0 WHEN 'completed' THEN 1 ELSE 2 END")
            ->orderBy('updated_at', 'desc')
            ->first();

        if (!$clientRequest) {
            return response()->json(['status' => 'success', 'data' => null]);
        }

        $activeProposal = $clientRequest->proposals->first();

        $activeJob = \App\Modules\Operations\Models\TechnicianJob::where('request_id', $clientRequest->id)
            ->whereNotIn('status', ['cancelled'])
            ->orderBy('created_at', 'desc')
            ->first();

        return response()->json([
            'status' => 'success',
            'data'   => [
                'job_id' => $activeJob?->id,
                'job_status' => $activeJob?->status,
                'settlement' => $clientRequest->settlement(),
                'travel' => TravelFeeService::summary($activeProposal),
                'quote' => $clientRequest->latestQuote(),
                'request' => [
                    'id'          => $clientRequest->id,
                    'title'       => $clientRequest->title,
                    'description' => $clientRequest->description,
                    'status'      => $clientRequest->status,
                    'category'    => $clientRequest->category?->name,
                    'created_at'  => $clientRequest->created_at,
                ],
                'address' => $clientRequest->address ? [
                    'label'     => $clientRequest->address->label,
                    'city'      => $clientRequest->address->city,
                    'address'   => $clientRequest->address->address,
                    'latitude'  => $clientRequest->address->meta['latitude'] ?? null,
                    'longitude' => $clientRequest->address->meta['longitude'] ?? null,
                ] : null,
                'proposal' => $activeProposal ? [
                    'id'     => $activeProposal->id,
                    'price'  => $activeProposal->price,
                    'status' => $activeProposal->status,
                ] : null,
                'technician' => $activeProposal?->technician ? [
                    'id'          => $activeProposal->technician->id,
                    'name'        => $activeProposal->technician->name,
                    'phone'       => $activeProposal->technician->phone,
                    'avatar'      => $activeProposal->technician->avatar_url,
                    'rating'      => $activeProposal->technician->rating,
                    'num_reviews' => $activeProposal->technician->num_reviews,
                ] : null,
            ],
        ]);
    }
}
