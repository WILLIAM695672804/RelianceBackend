<?php

namespace App\Modules\Kyc\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Kyc\Models\KycDocument;
use App\Support\SignedFileUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class KycController extends Controller
{
    public function myDocuments()
    {
        $docs = KycDocument::where('user_id', auth()->id())->get();
        $docs->transform(function ($doc) {
            $doc->url = $doc->temporaryUrl();
            return $doc;
        });
        return response()->json($docs);
    }

    public function upload(Request $request)
    {
        $request->validate([
            'type' => 'required|string',
            'document' => 'required|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);

        $path = $request->file('document')->store('kyc', 'local');

        $doc = KycDocument::create([
            'user_id' => auth()->id(),
            'type' => $request->type,
            'file_path' => $path,
            'status' => 'pending',
        ]);

        return response()->json([
            'message' => 'Document KYC soumis',
            'document' => [
                'id' => $doc->id,
                'type' => $doc->type,
                'status' => $doc->status,
                'url' => $doc->temporaryUrl()
            ],
        ]);
    }
    /**
     * GET /v1/auth/kyc/documents/{id}/fichier — fichier servi sur présentation d'une URL temporaire signée.
     */
    public function file(Request $request, string $id)
    {
        if (!SignedFileUrl::isValid('kyc', $id, $request->query('expires'), $request->query('signature'))) {
            abort(403, 'Lien expiré ou invalide.');
        }

        $doc = KycDocument::findOrFail($id);
        if (!Storage::disk('local')->exists($doc->file_path)) {
            abort(404);
        }

        return Storage::disk('local')->response($doc->file_path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function adminIndex(Request $request)
    {
        $query = KycDocument::with('user');

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        if ($request->has('type')) {
            $query->where('type', $request->type);
        }

        if ($request->has('search')) {
            $search = $request->search;
            $query->whereHas('user', function ($q) use ($search) {
                $q->where('name', 'ilike', "%{$search}%")
                  ->orWhere('email', 'ilike', "%{$search}%");
            });
        }

        $docs = $query->orderBy('created_at', 'desc')->paginate(20);

        $docs->getCollection()->transform(function ($doc) {
            $doc->url = $doc->temporaryUrl();
            return $doc;
        });

        return response()->json($docs);
    }

    public function validateDocument(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:approved,rejected',
            // Un rejet doit être motivé : le demandeur doit savoir quoi corriger.
            'rejection_reason' => 'required_if:status,rejected|nullable|string',
        ]);

        $doc = KycDocument::findOrFail($id);
        $changed = $doc->status !== $request->status;

        $doc->update([
            'status' => $request->status,
            'rejection_reason' => $request->rejection_reason,
            'validated_by' => auth()->id(),
        ]);

        event(new \App\Events\KycStatusChanged(
            $doc->user_id,
            $request->status,
            $request->rejection_reason
        ));

        if ($changed) {
            $this->notifyDecision($doc);
        }

        return response()->json([
            'message' => 'KYC mis à jour',
            'document' => $doc,
        ]);
    }

    /** Un refus est annoncé aussitôt, avec son motif ; l'accord, une seule fois, quand tout est validé. */
    private function notifyDecision(KycDocument $doc): void
    {
        $notifications = app(\App\Modules\Notification\Services\NotificationService::class);
        $channels = ['in_app', 'push', 'email'];
        $payload = ['type' => 'kyc_status', 'status' => $doc->status, 'document' => $doc->type];

        if ($doc->status === 'rejected') {
            $name = KycDocument::REQUIRED[$doc->type] ?? 'Justificatif';
            $notifications->send($doc->user_id, "Pièce refusée : {$name}",
                "Motif : {$doc->rejection_reason}. Envoyez une nouvelle version pour poursuivre la vérification.", $payload, $channels);
        } elseif ($doc->user?->hasApprovedKyc()) {
            $notifications->send($doc->user_id, 'Identité vérifiée', 'Tous vos documents sont validés.', $payload, $channels);
        }
    }
}
