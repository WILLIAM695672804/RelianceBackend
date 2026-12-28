<?php

namespace App\Modules\Finance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\Wallet;
use App\Modules\Finance\Services\PaymentGateway\PaymentGatewayFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Encaissement : demande de paiement, puis suivi jusqu'à son état définitif.
 */
class PaymentCollector
{
    private const SUCCESS = ['SUCCESSFUL', 'SUCCESS', 'COMPLETED', 'COMPLETE'];
    private const FAILURE = ['FAILED', 'EXPIRED', 'CANCELED', 'CANCELLED'];

    /** Fapshi limite à six consultations par minute et par transaction. */
    private const CHECK_INTERVAL = 11;

    /**
     * Enregistre le paiement AVANT de solliciter le prestataire : une panne entre les deux laisse une trace
     * à rapprocher, jamais un débit inconnu de Reliance.
     *
     * @return array{payment: Payment, message: ?string, instructions: ?array}
     */
    public function start(User $user, string $method, int $amount, ?string $phone, array $metadata, string $description): array
    {
        [$payment, $resumed] = DB::transaction(function () use ($user, $method, $amount, $phone, $metadata) {
            $wallet = Wallet::firstOrCreate(['user_id' => $user->id, 'currency' => 'XAF'], ['balance' => 0]);
            Wallet::whereKey($wallet->id)->lockForUpdate()->first();

            // Double appui ou renvoi après une coupure : la demande en cours est reprise, sans second débit.
            if ($method !== 'bank_transfer') {
                $current = Payment::where('payer_id', $user->id)->whereNull('payee_id')
                    ->where('status', 'pending')->where('method', $method)->where('amount', $amount)
                    ->where('created_at', '>', now()->subMinutes(2))
                    ->whereRaw("metadata->>'phone_number' = ?", [(string) $phone])
                    ->whereRaw("metadata->>'type' = ?", [$metadata['type']])
                    ->first();
                if ($current) {
                    return [$current, true];
                }
            }

            return [Payment::create([
                'payer_id' => $user->id,
                'method' => $method,
                'amount' => $amount,
                'currency' => 'XAF',
                'status' => 'pending',
                'created_at' => now(),
                'metadata' => $metadata + [
                    'phone_number' => $phone,
                    'provider' => $method === 'bank_transfer' ? 'bank_transfer' : PaymentGatewayFactory::provider(),
                ],
            ]), false];
        });

        if ($resumed) {
            return ['payment' => $payment, 'message' => null, 'instructions' => null];
        }

        $result = PaymentGatewayFactory::make($method)
            ->initiate((float) $amount, 'XAF', (string) $phone, ['payment_id' => $payment->id, 'description' => $description]);

        // Une notification peut avoir déjà réglé le paiement : seul un paiement en attente change d'état.
        Payment::whereKey($payment->id)->update(['external_ref' => $result['external_ref']]);
        if (!$result['success']) {
            Payment::whereKey($payment->id)->where('status', 'pending')->update(['status' => 'failed']);
        }

        return [
            'payment' => $payment->fresh(),
            'message' => $result['success'] ? null : ($result['raw']['message'] ?? null),
            'instructions' => $result['raw']['instructions'] ?? null,
        ];
    }

    /**
     * Aligne un paiement en attente sur l'état constaté chez le prestataire, seule source de vérité.
     * `$force` : consultation immédiate, pour une notification du prestataire.
     */
    public function refresh(Payment $payment, string $source, bool $force = false): Payment
    {
        if ($payment->status !== 'pending' || !$payment->payer_id || $payment->method === 'bank_transfer') {
            return $payment;
        }
        // Référence absente : la demande est en cours d'envoi, ou le serveur s'est arrêté pendant celle-ci.
        $provider = $payment->metadata['provider'] ?? null;
        $reference = $payment->external_ref ?: ($provider === 'fapshi' ? $payment->id : null);
        $throttled = !Cache::add("paiement:verification:{$payment->id}", 1, self::CHECK_INTERVAL);
        if (!$reference || ($provider === 'fapshi' && $throttled && !$force)) {
            return $payment;
        }

        $result = PaymentGatewayFactory::make($payment->method, $provider)->checkStatus($reference);

        if (isset($result['external_ref']) && $result['external_ref'] !== $payment->external_ref) {
            Payment::whereKey($payment->id)->update(['external_ref' => $result['external_ref']]);
        }

        if (in_array($result['status'], self::SUCCESS, true)) {
            if ((isset($result['amount']) && abs($result['amount'] - (float) $payment->amount) >= 1)
                || (isset($result['payment_id']) && $result['payment_id'] !== $payment->id)) {
                Log::critical('Paiement incohérent avec le prestataire : non crédité', ['payment_id' => $payment->id, 'reference' => $reference]);
                return $payment;
            }
            app(WalletService::class)->settleRecharge(
                $payment->id,
                array_filter(['financial_transaction_id' => $result['financial_transaction_id'] ?? null]),
                $source,
            );
        } elseif (in_array($result['status'], self::FAILURE, true)
            || ($result['status'] === 'UNKNOWN' && $payment->created_at->lt(now()->subHour()))) {
            Payment::whereKey($payment->id)->where('status', 'pending')->update(['status' => 'failed']);
        }

        return $payment->fresh();
    }
}
