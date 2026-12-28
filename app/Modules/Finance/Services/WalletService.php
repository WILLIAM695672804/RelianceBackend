<?php

namespace App\Modules\Finance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PlatformRevenue;
use App\Modules\Finance\Models\Transaction;
use App\Modules\Finance\Models\Wallet;
use App\Modules\Governance\Services\AuditService;
use App\Modules\Notification\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mouvements de portefeuille idempotents et atomiques (verrouillage pessimiste).
 */
class WalletService
{
    public const ADMIN_CREDIT = 'admin_credit';

    /**
     * Règle un paiement de recharge en attente et crédite le portefeuille du payeur.
     * Idempotent : un paiement déjà réglé n'est jamais crédité deux fois.
     */
    public function settleRecharge(string $paymentId, array $metadata = [], string $source = 'recharge'): ?Payment
    {
        return DB::transaction(function () use ($paymentId, $metadata, $source) {
            $payment = Payment::where('id', $paymentId)->lockForUpdate()->first();
            if (!$payment || $payment->status !== 'pending') {
                return null;
            }

            $payment->update([
                'status' => 'settled',
                'settled_at' => now(),
                'metadata' => array_merge($payment->metadata ?? [], $metadata),
            ]);

            if ($payment->payer_id) {
                $wallet = Wallet::xaf()->where('user_id', $payment->payer_id)->lockForUpdate()->first();
                if ($wallet) {
                    // Frais annoncés et figés à la demande de recharge.
                    $fees = (float) ($payment->metadata['fees'] ?? 0);
                    $net = (float) $payment->amount - $fees;
                    $wallet->increment('balance', $net);
                    $balance = $wallet->fresh()->balance;
                    Transaction::create([
                        'id' => (string) Str::uuid(),
                        'wallet_id' => $wallet->id,
                        'amount' => $net,
                        'balance_after' => $balance,
                        'type' => 'credit',
                        'related_payment' => $payment->id,
                        'meta' => ['source' => $source] + ($fees > 0 ? ['fees' => $fees] : []),
                    ]);
                    if ($fees > 0) {
                        PlatformRevenue::create(['payment_id' => $payment->id, 'source' => 'recharge_commission', 'amount' => $fees, 'currency' => $payment->currency]);
                    }

                    $payerId = $payment->payer_id;
                    DB::afterCommit(function () use ($payment, $payerId, $balance) {
                        try {
                            event(new \App\Events\PaymentSettled($payment));
                            event(new \App\Events\BalanceUpdated($payerId, $balance, 'wallet_recharge'));
                        } catch (\Throwable $e) {
                            \Log::warning('Diffusion crédit portefeuille échouée : ' . $e->getMessage());
                        }
                    });
                }
            }

            return $payment->fresh();
        });
    }

    /**
     * Recharge manuelle par un administrateur, sans frais, tracée dans le journal d'audit.
     * Idempotente par `$operationId` : le verrou du portefeuille sérialise les envois simultanés.
     */
    public function creditByAdmin(User $user, User $admin, int $amount, string $reason, string $operationId): Transaction
    {
        return DB::transaction(function () use ($user, $admin, $amount, $reason, $operationId) {
            Wallet::firstOrCreate(['user_id' => $user->id, 'currency' => 'XAF'], ['balance' => 0]);
            $wallet = Wallet::xaf()->where('user_id', $user->id)->lockForUpdate()->firstOrFail();

            $done = Transaction::where('wallet_id', $wallet->id)->whereRaw("meta->>'operation_id' = ?", [$operationId])->first();
            if ($done) {
                return $done;
            }

            $wallet->increment('balance', $amount);
            $balance = (float) $wallet->fresh()->balance;
            $transaction = Transaction::create([
                'wallet_id' => $wallet->id,
                'amount' => $amount,
                'balance_after' => $balance,
                'type' => 'credit',
                'meta' => ['source' => self::ADMIN_CREDIT, 'reason' => $reason, 'credited_by' => $admin->id, 'operation_id' => $operationId],
            ]);
            AuditService::log('wallet.admin_credit', 'wallet', $wallet->id, [
                'user_id' => $user->id, 'amount' => $amount, 'reason' => $reason, 'transaction_id' => $transaction->id,
            ]);

            DB::afterCommit(function () use ($user, $amount, $balance, $reason) {
                try {
                    event(new \App\Events\BalanceUpdated($user->id, $balance, self::ADMIN_CREDIT));
                    app(NotificationService::class)->send(
                        $user->id,
                        'Portefeuille rechargé',
                        'Reliance a crédité votre portefeuille de ' . number_format($amount, 0, ',', ' ') . " FCFA. Motif : {$reason}",
                        ['type' => 'wallet_credited'],
                        ['in_app', 'push']
                    );
                } catch (\Throwable $e) {
                    \Log::warning('Notification de recharge administrateur échouée : ' . $e->getMessage());
                }
            });

            return $transaction;
        });
    }
}
