<?php

namespace App\Modules\Operations\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Modules\Finance\Models\Wallet;
use App\Modules\Finance\Services\EscrowService;
use App\Modules\Operations\Models\Quote;
use App\Modules\Operations\Models\Invoice;
use App\Modules\Operations\Requests\StoreQuoteRequest;
use App\Modules\Operations\Resources\QuoteResource;
use App\Modules\Matching\Models\ClientRequest;

class QuoteController extends Controller
{
    /**
     * Liste des devis pour une demande client.
     */
    public function index(Request $request, string $requestId)
    {
        $clientRequest = ClientRequest::findOrFail($requestId);
        if (!$this->isParty($request->user(), $clientRequest)) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        $quotes = Quote::where('request_id', $requestId)
            ->with('issuer')
            ->orderBy('created_at', 'desc')
            ->get();

        return QuoteResource::collection($quotes);
    }

    /**
     * Créer un devis (technicien uniquement).
     */
    public function store(StoreQuoteRequest $request)
    {
        $user = $request->user();
        $validated = $request->validated();

        // Seul le technicien dont la proposition a été acceptée peut chiffrer la demande.
        $mandated = \App\Modules\Matching\Models\Proposal::where('request_id', $validated['request_id'])
            ->where('technician_id', $user->id)
            ->where('status', 'accepted')
            ->exists();
        if (!$mandated) {
            return response()->json(['message' => 'Vous n\'êtes pas mandaté sur cette demande.'], 403);
        }

        if ($this->alreadyAccepted($validated['request_id'])) {
            return response()->json(['message' => 'Un devis est déjà accepté pour cette demande.'], 422);
        }

        $quote = Quote::create([
            'request_id'   => $validated['request_id'],
            'issuer_id'    => $user->id,
            'total_amount' => $validated['total_amount'],
            'breakdown'    => $validated['breakdown'] ?? null,
            'status'       => 'draft',
            'valid_until'  => $validated['valid_until'] ?? null,
        ]);

        return new QuoteResource($quote);
    }

    /**
     * Voir un devis.
     */
    public function show(Request $request, string $id)
    {
        $quote = Quote::with(['issuer', 'request'])->findOrFail($id);
        if (!$this->isParty($request->user(), $quote->request)) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }
        return new QuoteResource($quote);
    }

    /**
     * Envoyer un devis au client (passer de draft à sent).
     */
    public function send(Request $request, string $id)
    {
        $quote = Quote::findOrFail($id);
        $user = $request->user();

        if ($quote->issuer_id !== $user->id) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        if ($quote->status !== 'draft') {
            return response()->json(['message' => 'Le devis ne peut être envoyé que depuis le statut brouillon'], 422);
        }

        if ($this->alreadyAccepted($quote->request_id)) {
            return response()->json(['message' => 'Un devis est déjà accepté pour cette demande.'], 422);
        }

        // Un seul devis à la fois : le nouveau remplace celui qui attendait une réponse.
        Quote::where('request_id', $quote->request_id)->where('id', '!=', $quote->id)
            ->whereIn('status', ['sent', 'countered'])->update(['status' => 'superseded']);
        $quote->update(['status' => 'sent']);

        // Broadcast to client
        $clientId = $quote->load('request')->request->client_id;
        event(new \App\Events\QuoteSubmitted($quote, $clientId));
        app(\App\Modules\Notification\Services\NotificationService::class)
            ->notifyQuoteReceived($clientId, $quote->id, $quote->request_id);

        return new QuoteResource($quote);
    }

    /**
     * Accepter un devis (client uniquement).
     * Crée la facture et bloque son montant ; 402 si le solde ne le permet pas.
     */
    public function accept(Request $request, string $id)
    {
        $quote = Quote::with('request')->findOrFail($id);
        $user = $request->user();

        if ($quote->request->client_id !== $user->id) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        if (!$quote->isAcceptable()) {
            return response()->json(['message' => 'Ce devis ne peut plus être accepté'], 422);
        }

        // Acceptation, facture et séquestre sont indissociables : sans fonds, rien n'est engagé et le
        // devis reste à accepter après recharge.
        try {
            $invoice = DB::transaction(function () use ($quote, $user) {
                $locked = Quote::whereKey($quote->id)->lockForUpdate()->firstOrFail();
                $clientRequest = ClientRequest::whereKey($quote->request_id)->lockForUpdate()->firstOrFail();
                if (!$locked->isAcceptable() || $clientRequest->status === 'cancelled' || $this->alreadyAccepted($quote->request_id)) {
                    return null;
                }
                $quote->update(['status' => 'accepted']);
                $invoice = Invoice::create([
                    'quote_id'   => $quote->id,
                    'client_id'  => $user->id,
                    'issuer_id'  => $quote->issuer_id,
                    'amount'     => $quote->total_amount,
                    'tax_amount' => 0,
                    'status'     => 'unpaid',
                ]);
                $quote->request->update(['status' => 'assigned']);
                if (!Wallet::xaf()->where('user_id', $user->id)->exists()) {
                    throw new \DomainException('Solde insuffisant');
                }
                app(EscrowService::class)->placeHold($user->id, (float) $invoice->amount, 'invoice:' . $invoice->id);

                return $invoice;
            });
        } catch (\DomainException $e) {
            $available = (float) (Wallet::xaf()->where('user_id', $user->id)->first()?->availableBalance() ?? 0);
            $missing = max(0, (float) $quote->total_amount - $available);

            return response()->json([
                'message' => 'Solde insuffisant : rechargez votre portefeuille d\'au moins '
                    . number_format($missing, 0, ',', ' ') . ' FCFA pour accepter ce devis.',
                'data' => ['escrow' => 'insufficient_funds', 'available' => $available, 'missing' => $missing],
            ], 402);
        }

        if (!$invoice) {
            return response()->json(['message' => 'Ce devis ne peut plus être accepté'], 422);
        }

        event(new \App\Events\InvoiceCreated($invoice, $user->id));

        // Le cockpit du technicien se met à jour : il peut commencer les travaux.
        $job = \App\Modules\Operations\Models\TechnicianJob::where('request_id', $quote->request_id)
            ->whereNotIn('status', ['cancelled', 'completed'])->latest()->first();
        if ($job) {
            event(new \App\Events\JobStatusChanged($job));
        }

        app(\App\Modules\Notification\Services\NotificationService::class)->send(
            $quote->issuer_id,
            'Devis accepté',
            'Votre devis a été accepté par le client.',
            ['type' => 'quote_accepted', 'quote_id' => $quote->id, 'request_id' => $quote->request_id],
            ['in_app', 'push']
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Devis accepté, facture générée',
            'data' => [
                'quote' => new QuoteResource($quote),
                'invoice_id' => $invoice->id,
                'escrow' => 'held',
            ]
        ]);
    }

    /**
     * Rejeter un devis (client uniquement).
     */
    public function reject(Request $request, string $id)
    {
        $quote = Quote::with('request')->findOrFail($id);
        $user = $request->user();

        if ($quote->request->client_id !== $user->id) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }

        if (!$quote->isAcceptable()) {
            return response()->json(['message' => 'Ce devis ne peut plus être modifié'], 422);
        }

        $quote->update(['status' => 'rejected']);
        $this->notifyIssuer($quote, 'Devis refusé', 'Le client a refusé votre devis. Proposez-en un autre ou annulez la mission.', 'quote_rejected');

        return new QuoteResource($quote);
    }

    /**
     * Contre-proposition du client : le devis attend la réponse du technicien.
     */
    public function negotiate(Request $request, string $id)
    {
        $validated = $request->validate([
            'amount'  => 'required|numeric|min:1',
            'message' => 'nullable|string|max:500',
        ]);
        $quote = Quote::with('request')->findOrFail($id);

        if ($quote->request->client_id !== $request->user()->id) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }
        if (!$quote->isAcceptable()) {
            return response()->json(['message' => 'Ce devis ne peut plus être négocié'], 422);
        }
        if ((float) $validated['amount'] >= (float) $quote->total_amount) {
            return response()->json(['message' => 'Proposez un montant inférieur à celui du devis.'], 422);
        }

        $quote->update([
            'status' => 'countered', 'counter_amount' => $validated['amount'], 'counter_message' => $validated['message'] ?? null,
        ]);
        $this->notifyIssuer(
            $quote,
            'Le client négocie votre devis',
            'Il propose ' . number_format((float) $validated['amount'], 0, ',', ' ') . ' FCFA au lieu de '
                . number_format((float) $quote->total_amount, 0, ',', ' ') . ' FCFA.',
            'quote_countered'
        );

        return new QuoteResource($quote);
    }

    /**
     * Réponse du technicien : accepter le montant proposé ou maintenir le sien. Dans les deux cas, le
     * devis revient au client, qui seul l'accepte et en bloque le montant.
     */
    public function answerCounter(Request $request, string $id)
    {
        $validated = $request->validate(['accept' => 'required|boolean']);
        $quote = Quote::with('request')->findOrFail($id);

        if ($quote->issuer_id !== $request->user()->id) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }
        if ($quote->status !== 'countered') {
            return response()->json(['message' => 'Aucune contre-proposition en attente sur ce devis'], 422);
        }

        $updates = ['status' => 'sent', 'counter_amount' => null, 'counter_message' => null];
        if ($validated['accept']) {
            $updates['total_amount'] = $quote->counter_amount;
            if ($quote->breakdown) {
                $updates['breakdown'] = [...$quote->breakdown, [
                    'label' => 'Remise négociée', 'amount' => (float) $quote->counter_amount - (float) $quote->total_amount,
                ]];
            }
        }
        $quote->update($updates);

        $clientId = $quote->request->client_id;
        event(new \App\Events\QuoteSubmitted($quote, $clientId));
        app(\App\Modules\Notification\Services\NotificationService::class)->send(
            $clientId,
            $validated['accept'] ? 'Votre prix est accepté' : 'Le technicien maintient son devis',
            ($validated['accept'] ? 'Validez le devis de ' : 'Son devis reste à ')
                . number_format((float) $quote->total_amount, 0, ',', ' ') . ' FCFA'
                . ($validated['accept'] ? ' pour que les travaux commencent.' : ' : acceptez-le, négociez encore ou annulez la mission.'),
            ['type' => 'quote_received', 'quote_id' => $quote->id, 'request_id' => $quote->request_id],
            ['in_app', 'push']
        );

        return new QuoteResource($quote);
    }

    /** Un devis et sa négociation ne regardent que le client, le technicien retenu et l'administration. */
    private function isParty(\App\Modules\Auth\Models\User $user, ClientRequest $request): bool
    {
        return $request->client_id === $user->id
            || $request->proposals()->where('technician_id', $user->id)->where('status', 'accepted')->exists()
            || $user->hasRole('admin');
    }

    private function alreadyAccepted(string $requestId): bool
    {
        return Quote::where('request_id', $requestId)->where('status', 'accepted')->exists();
    }

    private function notifyIssuer(Quote $quote, string $title, string $body, string $type): void
    {
        app(\App\Modules\Notification\Services\NotificationService::class)->send(
            $quote->issuer_id, $title, $body,
            ['type' => $type, 'quote_id' => $quote->id, 'request_id' => $quote->request_id],
            ['in_app', 'push']
        );
    }
}
