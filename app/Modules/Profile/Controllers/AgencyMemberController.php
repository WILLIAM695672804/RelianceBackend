<?php

namespace App\Modules\Profile\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use App\Modules\Profile\Models\AgencyMembership;
use App\Modules\Profile\Models\Agency;
use App\Modules\Profile\Services\AgencyInvitationService;
use Illuminate\Http\Request;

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

        if (AgencyMembership::where('agency_id', $id)->where('user_id', $userId)->delete()) {
            app(AgencyInvitationService::class)->notifyRemoval($agency, $userId);
        }

        return response()->json(['message' => 'Membre retiré']);
    }
}
