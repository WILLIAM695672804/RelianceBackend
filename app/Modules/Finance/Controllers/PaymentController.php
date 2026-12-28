<?php

namespace App\Modules\Finance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\Wallet;
use App\Modules\Finance\Models\Transaction;
use App\Modules\Finance\Resources\PaymentResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Modules\Finance\Services\WalletService;
use App\Modules\Finance\Services\PaymentCollector;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    private const FAILED = 'Le paiement n\'a pas abouti. Vérifiez votre solde, puis réessayez.';

    /**
     * GET /v1/payments — List user's payments (as payer or payee).
     */
    public function index(Request $request)
    {
        $userId = $request->user()->id;

        $payments = Payment::where('payer_id', $userId)
            ->orWhere('payee_id', $userId)
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        return PaymentResource::collection($payments);
    }

    /**
     * GET /v1/payments/{id} — Show a single payment.
     */
    public function show(Request $request, string $id, PaymentCollector $collector)
    {
        $userId = $request->user()->id;

        $payment = Payment::where('id', $id)
            ->where(function ($q) use ($userId) {
                $q->where('payer_id', $userId)
                  ->orWhere('payee_id', $userId);
            })
            ->firstOrFail();

        // L'application interroge cet état pendant l'attente : une notification perdue ne la bloque pas.
        if (($payment->metadata['provider'] ?? null) === 'fapshi') {
            try {
                $payment = $collector->refresh($payment, 'gateway_callback');
            } catch (\Throwable $e) {
                Log::warning('État du paiement indisponible', ['payment_id' => $payment->id, 'erreur' => $e->getMessage()]);
            }
        }

        return new PaymentResource($payment);
    }

    /**
     * POST /v1/payments/{id}/confirm — Confirmation d'un paiement en attente.
     *
     * - virement bancaire : confirmation manuelle, réservée à l'administrateur ;
     * - MoMo / OM / carte : l'état est vérifié auprès de la passerelle, jamais déclaré par l'appelant.
     */
    public function confirm(Request $request, string $id, WalletService $wallets, PaymentCollector $collector)
    {
        $user = $request->user();
        $payment = Payment::findOrFail($id);

        if ($payment->payer_id !== $user->id && !$user->hasRole('admin')) {
            return response()->json(['message' => 'Non autorisé'], 403);
        }
        if ($payment->status !== 'pending') {
            return response()->json(['message' => 'Paiement déjà traité'], 409);
        }

        if ($payment->method === 'bank_transfer') {
            if (!$user->hasRole('admin')) {
                return response()->json(['message' => 'Un virement est confirmé par un administrateur après vérification.'], 403);
            }
        } else {
            try {
                $payment = $collector->refresh($payment, 'confirmation');
            } catch (\Throwable $e) {
                return response()->json(['message' => 'Vérification auprès de la passerelle impossible.'], 502);
            }

            return match ($payment->status) {
                'settled' => response()->json(['message' => 'Paiement confirmé', 'payment' => new PaymentResource($payment)]),
                'failed' => response()->json(['message' => self::FAILED, 'status' => 'failed'], 422),
                default => response()->json(['message' => 'Paiement non encore confirmé par la passerelle.', 'status' => 'PENDING'], 202),
            };
        }

        $settled = $wallets->settleRecharge($payment->id, [], 'confirmation');
        if (!$settled) {
            return response()->json(['message' => 'Paiement déjà traité'], 409);
        }

        return response()->json([
            'message' => 'Paiement confirmé',
            'payment' => new PaymentResource($settled),
        ]);
    }
}
