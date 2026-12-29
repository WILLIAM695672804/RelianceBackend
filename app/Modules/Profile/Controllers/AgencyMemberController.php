<?php

namespace App\Modules\Profile\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use App\Modules\Profile\Models\AgencyMembership;
use App\Modules\Profile\Models\Agency;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AgencyMemberController extends Controller
{
    /** Identité seule : ni courriel, ni téléphone, ni métadonnées des membres. */
    private const IDENTITY = 'user:id,name,avatar_url,verified';

    /**
     * GET /v1/agencies/{id}/members — List members of an agency.
     */
    public function index(Request $request, string $id)
    {
        $agency = Agency::findOrFail($id);
        if (!$request->user()->hasRole('admin') && !$agency->hasMember($request->user()->id)) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        $members = AgencyMembership::where('agency_id', $id)
            ->with(self::IDENTITY)
            ->orderBy('joined_at')
            ->get();

        return response()->json(['data' => $members]);
    }

    /**
     * POST /v1/agencies/{id}/members — Add a technician to the agency.
     */
    public function store(Request $request, string $id)
    {
        $request->validate([
            'user_id' => 'required|uuid|exists:users,id',
            'role' => 'sometimes|in:member,admin',
        ]);

        $agency = Agency::findOrFail($id);

        // Seul un administrateur de l'agence peut y rattacher un membre.
        if (!$agency->isAdmin($request->user()->id)) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        $user = User::findOrFail($request->user_id);
        if (!$user->hasRole('technicien') || !$user->is_active) {
            return response()->json(['message' => 'Seul un technicien au compte actif peut rejoindre une agence.'], 422);
        }

        // Check if already member
        $existing = AgencyMembership::where('agency_id', $id)
            ->where('user_id', $request->user_id)
            ->exists();

        if ($existing) {
            return response()->json(['message' => 'L\'utilisateur est déjà membre'], 422);
        }

        $member = AgencyMembership::create([
            'id' => (string) Str::uuid(),
            'agency_id' => $id,
            'user_id' => $request->user_id,
            'role' => $request->role ?? 'member',
        ]);

        return response()->json([
            'message' => 'Membre ajouté',
            'data' => $member->load(self::IDENTITY),
        ], 201);
    }

    /**
     * DELETE /v1/agencies/{id}/members/{userId} — Remove a member.
     */
    public function destroy(Request $request, string $id, string $userId)
    {
        $agency = Agency::findOrFail($id);

        // Seul un administrateur de l'agence peut en retirer un membre.
        if (!$agency->isAdmin($request->user()->id)) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        // Ni soi-même, ni le compte agence titulaire : l'agence resterait sans responsable.
        if ($userId === $request->user()->id || User::find($userId)?->hasRole('agence')) {
            return response()->json(['message' => 'Impossible de retirer le propriétaire'], 422);
        }

        AgencyMembership::where('agency_id', $id)
            ->where('user_id', $userId)
            ->delete();

        return response()->json(['message' => 'Membre retiré']);
    }
}
