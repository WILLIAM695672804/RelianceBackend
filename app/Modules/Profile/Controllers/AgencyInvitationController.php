<?php

namespace App\Modules\Profile\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use App\Modules\Profile\Models\Agency;
use App\Modules\Profile\Models\AgencyInvitation;
use App\Modules\Profile\Services\AgencyInvitationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AgencyInvitationController extends Controller
{
    public function __construct(private readonly AgencyInvitationService $service)
    {
    }

    /**
     * GET /v1/agencies/{id}/invitations — En attente, refusées et expirées.
     */
    public function index(Request $request, string $id): JsonResponse
    {
        $agency = $this->administered($request, $id);
        $invitations = AgencyInvitation::with('technician:id,name,avatar_url,verified')->where('agency_id', $agency->id)
            ->whereIn('status', ['pending', 'declined'])->latest()->latest('expires_at')->limit(50)->get();

        return response()->json(['data' => $invitations->map($this->forAgency(...))]);
    }

    /**
     * POST /v1/agencies/{id}/invitations — `user_id` (annuaire) ou `contact` (courriel ou téléphone).
     */
    public function store(Request $request, string $id): JsonResponse
    {
        $agency = $this->administered($request, $id);
        $data = $request->validate([
            'user_id' => 'required_without:contact|nullable|uuid|exists:users,id',
            'contact' => ['required_without:user_id', 'nullable', 'string', 'max:255', function ($attribute, $value, $fail) {
                if (!filter_var(trim($value), FILTER_VALIDATE_EMAIL) && (str_contains($value, '@') || !AgencyInvitation::phoneDigits($value))) {
                    $fail('Indiquez une adresse e-mail ou un numéro de téléphone valide.');
                }
            }],
            'role' => 'sometimes|in:member,admin',
        ]);
        $technician = isset($data['user_id']) ? User::findOrFail($data['user_id']) : null;

        return $this->attempt(function () use ($agency, $request, $technician, $data) {
            $invitation = $this->service->invite($agency, $request->user(), $technician, $technician ? null : $data['contact'], $data['role'] ?? 'member');

            return response()->json([
                'message' => 'Invitation envoyée : le technicien doit la confirmer.',
                'data' => $this->forAgency($invitation),
            ], 201);
        });
    }

    /**
     * DELETE /v1/agencies/{id}/invitations/{invitationId}
     */
    public function destroy(Request $request, string $id, string $invitationId): JsonResponse
    {
        $agency = $this->administered($request, $id);
        $invitation = AgencyInvitation::where('agency_id', $agency->id)->findOrFail($invitationId);

        return $this->attempt(function () use ($invitation) {
            $this->service->cancel($invitation);

            return response()->json(['message' => 'Invitation annulée']);
        });
    }

    /**
     * GET /v1/agency-invitations — Invitations en attente du technicien connecté.
     */
    public function mine(Request $request): JsonResponse
    {
        $invitations = AgencyInvitation::with('agency')->open()->addressedTo($request->user())->latest()->get();

        return response()->json(['data' => $invitations->map(fn (AgencyInvitation $i) => [
            'id' => $i->id,
            'role' => $i->role,
            'expires_at' => $i->expires_at->toIso8601String(),
            'created_at' => $i->created_at->toIso8601String(),
            'agency' => $i->agency->only(['id', 'name', 'description', 'address']),
        ])]);
    }

    /**
     * POST /v1/agency-invitations/{id}/accept
     */
    public function accept(Request $request, string $id): JsonResponse
    {
        $invitation = $this->addressed($request, $id);

        return $this->attempt(function () use ($invitation, $request) {
            $this->service->accept($invitation, $request->user());

            return response()->json(['message' => "Vous faites désormais partie de l'agence {$invitation->agency->name}."]);
        });
    }

    /**
     * POST /v1/agency-invitations/{id}/decline
     */
    public function decline(Request $request, string $id): JsonResponse
    {
        $invitation = $this->addressed($request, $id);

        return $this->attempt(function () use ($invitation, $request) {
            $this->service->decline($invitation, $request->user());

            return response()->json(['message' => 'Invitation refusée.']);
        });
    }

    /**
     * POST /v1/my-agency/leave
     */
    public function leave(Request $request): JsonResponse
    {
        return $this->attempt(function () use ($request) {
            $this->service->leave($request->user());

            return response()->json(['message' => 'Vous avez quitté l\'agence.']);
        });
    }

    private function administered(Request $request, string $id): Agency
    {
        $agency = Agency::findOrFail($id);
        abort_unless($agency->isAdmin($request->user()->id), 403, 'Non autorisé');

        return $agency;
    }

    private function addressed(Request $request, string $id): AgencyInvitation
    {
        return AgencyInvitation::with('agency')->addressedTo($request->user())->findOrFail($id);
    }

    /** Invité par son contact, le technicien n'est pas nommé : l'agence apprendrait à qui est ce numéro. */
    private function forAgency(AgencyInvitation $invitation): array
    {
        $technician = $invitation->contact ? null : $invitation->technician;

        return [
            'id' => $invitation->id,
            'contact' => $invitation->contact,
            'technician' => $technician?->only(['id', 'name', 'avatar_url', 'verified']),
            'role' => $invitation->role,
            'status' => $invitation->currentStatus(),
            'expires_at' => $invitation->expires_at->toIso8601String(),
            'created_at' => $invitation->created_at->toIso8601String(),
        ];
    }

    private function attempt(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
