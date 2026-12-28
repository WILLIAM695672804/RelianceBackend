<?php

namespace App\Console\Commands;

use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Services\PaymentCollector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Filet de sécurité : Fapshi n'envoie qu'une notification par événement, sans jamais la réémettre.
 */
class ReconcilePaymentsCommand extends Command
{
    protected $signature = 'paiements:rapprocher';
    protected $description = 'Vérifie auprès de Fapshi les paiements restés en attente';

    public function handle(PaymentCollector $collector): int
    {
        // Les plus récents d'abord : un client attend devant son écran.
        $payments = Payment::where('status', 'pending')->whereNotNull('payer_id')->whereNull('payee_id')
            ->whereRaw("metadata->>'provider' = 'fapshi'")
            ->whereBetween('created_at', [now()->subDays(7), now()->subMinute()])
            ->orderByDesc('created_at')->limit(100)->get();

        foreach ($payments as $payment) {
            try {
                $collector->refresh($payment, 'gateway_callback');
            } catch (\Throwable $e) {
                Log::warning('Rapprochement impossible', ['payment_id' => $payment->id, 'erreur' => $e->getMessage()]);
            }
        }
        $this->info("{$payments->count()} paiement(s) vérifié(s).");

        return self::SUCCESS;
    }
}
