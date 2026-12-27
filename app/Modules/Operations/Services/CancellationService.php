<?php

namespace App\Modules\Operations\Services;

use App\Modules\Finance\Models\Hold;
use App\Modules\Finance\Services\EscrowService;
use App\Modules\Finance\Services\TravelFeeService;
use App\Modules\Matching\Models\ClientRequest;
use App\Modules\Matching\Models\Proposal;
use App\Modules\Operations\Models\Invoice;
use App\Modules\Operations\Models\Quote;
use App\Modules\Operations\Models\TechnicianJob;

/** Effets financiers d'une annulation, quel qu'en soit l'auteur. */
class CancellationService
{
    public function __construct(private EscrowService $escrow, private TravelFeeService $travel)
    {
    }

    /** Le technicien s'est déplacé : son transport lui est dû si le client annule. */
    public static function hasTravelled(?string $jobStatus): bool
    {
        return in_array($jobStatus, ['en_route', 'arrived', 'in_progress'], true);
    }

    /**
     * Désaccord sur le prix : le technicien est sur place et le client a refusé ou contesté son devis.
     * Un simple devis sans réponse ne suffit pas, pour qu'il ne puisse se faire payer sans motif.
     */
    public static function isDisagreement(TechnicianJob $job, string $status): bool
    {
        return $status === 'arrived'
            && !Quote::where('request_id', $job->request_id)->where('status', 'accepted')->exists()
            && Quote::where('request_id', $job->request_id)->whereIn('status', ['rejected', 'countered'])->exists();
    }

    /** Clôt la demande, rend le montant du devis et règle le transport. À appeler dans une transaction. */
    public function close(ClientRequest $request, bool $payTravel): void
    {
        $this->travel->settle($request, $payTravel);

        $invoices = Invoice::whereHas('quote', fn ($q) => $q->where('request_id', $request->id))
            ->where('status', 'unpaid')->get();
        foreach ($invoices as $invoice) {
            Hold::where('reason', 'invoice:' . $invoice->id)->where('status', 'held')->get()
                ->each(fn ($hold) => $this->escrow->releaseHold($hold->id));
            $invoice->update(['status' => 'cancelled']);
        }

        Proposal::where('request_id', $request->id)->where('status', 'pending')->update(['status' => 'rejected']);
        $request->update(['status' => 'cancelled']);
    }
}
