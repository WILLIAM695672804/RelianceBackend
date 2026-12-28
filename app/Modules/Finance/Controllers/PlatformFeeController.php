<?php

namespace App\Modules\Finance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\PlatformFee;
use App\Modules\Finance\Services\PlatformFeeService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlatformFeeController extends Controller
{
    /**
     * GET /v1/admin/fees — List all platform fees.
     */
    public function index()
    {
        $fees = PlatformFee::orderBy('created_at', 'desc')->get();
        return response()->json(['data' => $fees]);
    }

    /**
     * POST /v1/admin/fees — Create a new platform fee.
     */
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:100',
            'fee_type' => 'required|in:percentage,fixed',
            // Un pourcentage est une fraction du montant (0,10 = 10 %) : au-delà de 1, les frais
            // dépasseraient le montant et le net du bénéficiaire serait négatif.
            'value' => ['required', 'numeric', 'min:0', Rule::when($request->input('fee_type') === 'percentage', ['max:1'])],
            'applies_to' => ['required', Rule::in(PlatformFeeService::APPLIES_TO)],
            'meta' => 'nullable|array',
        ]);

        $fee = PlatformFee::create($request->only([
            'name', 'fee_type', 'value', 'applies_to', 'meta',
        ]));

        return response()->json([
            'message' => 'Frais créé',
            'data' => $fee,
        ], 201);
    }

    /**
     * PUT /v1/admin/fees/{id} — Update a platform fee.
     */
    public function update(Request $request, string $id)
    {
        $fee = PlatformFee::findOrFail($id);

        $request->validate([
            'name' => 'sometimes|string|max:100',
            'fee_type' => 'sometimes|in:percentage,fixed',
            'value' => ['sometimes', 'numeric', 'min:0', Rule::when($request->input('fee_type', $fee->fee_type) === 'percentage', ['max:1'])],
            'applies_to' => ['sometimes', Rule::in(PlatformFeeService::APPLIES_TO)],
            'meta' => 'nullable|array',
        ]);

        $fee->update($request->only([
            'name', 'fee_type', 'value', 'applies_to', 'meta',
        ]));

        return response()->json([
            'message' => 'Frais mis à jour',
            'data' => $fee,
        ]);
    }

    /**
     * PATCH /v1/admin/fees/{id}/toggle — Toggle fee active/inactive.
     */
    public function toggle(string $id)
    {
        $fee = PlatformFee::findOrFail($id);
        $fee->update(['active' => !$fee->active]);

        return response()->json([
            'message' => $fee->active ? 'Frais activé' : 'Frais désactivé',
            'data' => $fee,
        ]);
    }
}
