<?php

namespace App\Modules\Finance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Finance\Models\Hold;
use App\Modules\Finance\Models\Wallet;
use App\Modules\Matching\Models\ClientRequest;
use App\Modules\Matching\Models\Proposal;

/**
 * Frais de transport : bloqués chez le client dès que le technicien accepte la demande, versés au
 * technicien au début des travaux ou en cas de désaccord sur le devis, rendus sinon.
 */
class TravelFeeService
{
    public const REASON = 'travel:';

    public function __construct(private EscrowService $escrow)
    {
    }

    /** Tarif de déplacement de la compétence demandée, à défaut de la première du technicien. */
    public static function feeFor(User $technician, ?string $skillId): float
    {
        $skill = $technician->skills->firstWhere('id', $skillId) ?? $technician->skills->first();

        return (float) ($skill?->pivot->travel_fee ?? 0);
    }

    /** Somme manquant au client pour couvrir `$amount` (0 si le solde suffit). */
    public static function missing(string $clientId, float $amount): float
    {
        $available = (float) (Wallet::xaf()->where('user_id', $clientId)->first()?->availableBalance() ?? 0);

        return max(0, $amount - $available);
    }

    /** @throws \DomainException si le solde du client ne suffit plus. */
    public function block(Proposal $proposal): void
    {
        $fee = (float) $proposal->travel_fee;
        if ($fee <= 0) {
            return;
        }
        $clientId = $proposal->request->client_id;
        if (self::missing($clientId, $fee) > 0) {
            throw new \DomainException('Solde insuffisant');
        }
        $this->escrow->placeHold($clientId, $fee, self::REASON . $proposal->id);
    }

    /** Verse le transport au technicien (`$pay`) ou le rend au client ; sans effet s'il est déjà réglé. */
    public function settle(ClientRequest $request, bool $pay): void
    {
        $proposal = $request->proposals()->where('status', 'accepted')->first();
        $hold = $proposal ? $this->holdOf($proposal, 'held') : null;
        if (!$hold) {
            return;
        }
        $pay
            ? $this->escrow->captureHold($hold->id, $proposal->technician_id, 'wallet', 'travel')
            : $this->escrow->releaseHold($hold->id);
    }

    /** @return array{status: string, amount: float}|null `due` avant l'accord du technicien, puis `held`, `paid` ou `refunded`. */
    public static function summary(?Proposal $proposal): ?array
    {
        if (!$proposal || (float) $proposal->travel_fee <= 0) {
            return null;
        }
        $hold = Hold::where('reason', self::REASON . $proposal->id)->latest('created_at')->first();
        $status = ['held' => 'held', 'captured' => 'paid', 'released' => 'refunded'][$hold?->status] ?? 'due';

        return ['status' => $status, 'amount' => (float) $proposal->travel_fee];
    }

    private function holdOf(Proposal $proposal, string $status): ?Hold
    {
        return Hold::where('reason', self::REASON . $proposal->id)->where('status', $status)->first();
    }
}
