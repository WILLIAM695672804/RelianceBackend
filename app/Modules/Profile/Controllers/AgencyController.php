<?php

namespace App\Modules\Profile\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use App\Modules\Profile\Models\Agency;
use App\Modules\Profile\Models\AgencyMembership;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AgencyController extends Controller
{
    /**
     * GET /v1/agencies — Toutes les agences (administrateurs de la plateforme).
     */
    public function index()
    {
        return response()->json(Agency::withCount('members')->orderByDesc('created_at')->paginate(20));
    }

    /**
     * POST /v1/agencies — Agence d'un compte qui n'en a pas encore : l'inscription la crée d'ordinaire.
     */
    public function store(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:255'] + $this->rules());
        $user = $request->user();
        if (!$user->hasRole('agence')) {
            return response()->json(['message' => 'Seul un compte agence peut créer une agence.'], 403);
        }

        $agency = Agency::createFor($user, $this->attributes($data));
        if (!$agency->wasRecentlyCreated) {
            return response()->json(['message' => 'Vous administrez déjà une agence.'], 422);
        }
        $this->syncAccount($user, $agency);

        return response()->json(['message' => 'Agence créée', 'data' => $agency], 201);
    }

    /**
     * GET /v1/agencies/{id} — Fiche et équipe, pour les membres et les administrateurs de la plateforme.
     */
    public function show(Request $request, string $id)
    {
        $agency = Agency::with(['members' => $this->identity(...)])->findOrFail($id);
        if (!$request->user()->hasRole('admin') && !$agency->hasMember($request->user()->id)) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        return response()->json(['data' => $agency]);
    }

    /**
     * PUT /v1/agencies/{id} — Un champ absent est conservé, un champ vide est effacé.
     */
    public function update(Request $request, string $id)
    {
        $agency = Agency::findOrFail($id);
        if (!$agency->isAdmin($request->user()->id)) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }
        $data = $request->validate(['name' => 'sometimes|required|string|max:255'] + $this->rules());

        DB::transaction(function () use ($agency, $data, $request) {
            $agency->fill($this->attributes($data));
            // Le nom présenté aux clients est celui que l'administrateur a validé.
            if ($agency->isDirty('name')) {
                $agency->validated_at = null;
            }
            $agency->save();
            $this->syncAccount($request->user(), $agency);
        });

        return response()->json(['message' => 'Agence mise à jour', 'data' => $agency]);
    }

    /**
     * GET /v1/my-agency — Agence du compte connecté, celle qu'il administre en priorité.
     */
    public function myAgency(Request $request)
    {
        $membership = AgencyMembership::where('user_id', $request->user()->id)
            ->orderByRaw("CASE WHEN role = 'admin' THEN 0 ELSE 1 END")->orderBy('joined_at')->first();
        if (!$membership) {
            return response()->json(['data' => null, 'message' => 'Vous n\'appartenez à aucune agence']);
        }

        return response()->json(['data' => Agency::with(['members' => $this->identity(...)])->find($membership->agency_id)]);
    }

    /**
     * PUT /v1/admin/agencies/{id}/validation — Seule une agence validée est présentée aux clients.
     */
    public function validation(Request $request, string $id)
    {
        $validated = $request->validate(['validated' => 'required|boolean'])['validated'];
        $agency = Agency::findOrFail($id);
        $agency->forceFill(['validated_at' => $validated ? ($agency->validated_at ?? now()) : null])->save();

        return response()->json(['message' => $validated ? 'Agence validée' : 'Validation retirée', 'data' => $agency]);
    }

    private function rules(): array
    {
        return [
            'description' => 'nullable|string',
            'address' => 'nullable|string|max:500',
            'phone' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
        ];
    }

    /** Les coordonnées vivent dans les colonnes `contact_*`. */
    private function attributes(array $data): array
    {
        $columns = ['name' => 'name', 'description' => 'description', 'address' => 'address', 'phone' => 'contact_phone', 'email' => 'contact_email'];

        return collect($data)->mapWithKeys(fn ($value, $field) => [$columns[$field] => $value])->all();
    }

    /** Identité seule : ni courriel, ni téléphone, ni métadonnées des membres. */
    private function identity($query): void
    {
        $query->select('users.id', 'users.name', 'users.avatar_url', 'users.verified');
    }

    /** L'application mobile lit le nom et l'adresse de l'agence dans les métadonnées du compte. */
    private function syncAccount(User $user, Agency $agency): void
    {
        if ($user->hasRole('agence')) {
            $user->meta = array_filter(['agency_name' => $agency->name, 'address' => $agency->address] + ($user->meta ?? []), fn ($v) => $v !== null);
            $user->save();
        }
    }
}
