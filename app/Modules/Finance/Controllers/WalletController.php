<?php

namespace App\Modules\Finance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\Wallet;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Resources\WalletResource;
use App\Modules\Finance\Resources\TransactionResource;
use App\Modules\Finance\Requests\RechargeWalletRequest;
use App\Modules\Finance\Services\PaymentCollector;
use App\Modules\Finance\Services\PlatformFeeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WalletController extends Controller
{
    /**
     * GET /v1/wallet — Show current user's wallet (create if absent).
     */
    public function show(Request $request)
    {
        $user = $request->user();

        // Admins don't need wallets — only clients, techniciens and agences
        if ($user->hasRole('admin')) {
            return response()->json(['message' => 'Les administrateurs n\'ont pas de wallet'], 403);
        }

        $wallet = Wallet::firstOrCreate(
            ['user_id' => $user->id, 'currency' => 'XAF'],
            ['id' => (string) Str::uuid(), 'balance' => 0]
        );

        return new WalletResource($wallet);
    }

    /**
     * POST /v1/wallet/recharge — Initiate a wallet recharge (creates pending payment).
     */
    public function recharge(RechargeWalletRequest $request, PaymentCollector $collector)
    {
        $result = $collector->start($request->user(), $request->method, (int) $request->amount, $request->phone_number, [
            ...$this->fees((float) $request->amount, 'recharge'),
            'type' => 'wallet_recharge',
        ], 'Recharge Reliance');
        $payment = $result['payment'];

        if ($payment->status === 'failed') {
            return response()->json([
                'message' => $result['message'] ?? 'Échec de l\'initiation du paiement',
                'payment_id' => $payment->id,
                'status' => 'failed',
            ], 422);
        }

        return response()->json([
            'message' => 'Paiement initié',
            'payment_id' => $payment->id,
            'external_ref' => $payment->external_ref,
            'status' => $payment->status,
            'instructions' => $result['instructions'],
        ]);
    }

    /**
     * GET /v1/wallet/transactions — Paginated transaction history.
     */
    public function transactions(Request $request)
    {
        $wallet = Wallet::xaf()->where('user_id', $request->user()->id)->firstOrFail();

        $transactions = $wallet->transactions()
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        return TransactionResource::collection($transactions);
    }

    /**
     * POST /v1/wallet/withdraw — Request a withdrawal (technician).
     */
    public function withdraw(Request $request)
    {
        $request->validate([
            'amount' => 'required|numeric|min:500',
            'method' => 'required|in:bank_transfer,momo,om,card',
            'phone_number' => 'required_if:method,momo,om|string',
        ]);

        return DB::transaction(function () use ($request) {
            $wallet = Wallet::xaf()->where('user_id', $request->user()->id)->lockForUpdate()->firstOrFail();

            if ($wallet->availableBalance() < $request->amount) {
                return response()->json(['message' => 'Solde insuffisant'], 422);
            }

            $payment = Payment::create([
                'payer_id' => null,
                'payee_id' => $request->user()->id,
                'method' => $request->method,
                'amount' => $request->amount,
                'currency' => $wallet->currency,
                'status' => 'pending',
                'metadata' => [
                    ...$this->fees((float) $request->amount, 'withdrawal'),
                    'type' => 'withdrawal',
                    'phone_number' => $request->phone_number ?? null,
                ],
            ]);

            return response()->json([
                'message' => 'Demande de retrait enregistrée',
                'payment_id' => $payment->id,
            ]);
        });
    }

    /** Frais figés à la demande : une révision ultérieure du barème ne modifie pas une opération en cours. */
    private function fees(float $amount, string $appliesTo): array
    {
        // Franc CFA sans décimales : les opérateurs refusent les montants fractionnaires.
        $fees = round(app(PlatformFeeService::class)->forAmount($amount, $appliesTo));
        abort_if($fees >= $amount, 422, 'Ce montant ne couvre pas les frais de l\'opération.');

        return ['fees' => $fees, 'net_amount' => $amount - $fees];
    }
}
