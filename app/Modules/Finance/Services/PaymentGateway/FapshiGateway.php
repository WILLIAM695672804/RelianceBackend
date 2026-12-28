<?php

namespace App\Modules\Finance\Services\PaymentGateway;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Passerelle Fapshi en « Direct Pay » : la demande arrive sur le téléphone du client, qui la valide
 * auprès de MTN ou d'Orange sans quitter Reliance. Aucune redirection, pas de carte bancaire.
 *
 * Fapshi n'offre aucune idempotence : une demande dont la réponse s'est perdue n'est jamais renvoyée.
 * Elle porte l'identifiant du paiement (`userId`), qui permet de la retrouver ensuite.
 *
 * @see https://docs.fapshi.com/fr/api-reference/endpoint/direct-pay
 */
class FapshiGateway implements PaymentGatewayInterface
{
    private const MEDIUMS = ['momo' => 'mobile money', 'om' => 'orange money'];

    public function __construct(private string $method = 'momo')
    {
    }

    public function initiate(float $amount, string $currency, string $phoneNumber, array $metadata = []): array
    {
        $paymentId = $metadata['payment_id'];
        $phone = preg_replace('/^(00|\+)?237(?=6\d{8}$)/', '', preg_replace('/[\s.\-]/', '', $phoneNumber));

        try {
            $response = $this->http()->post('/direct-pay', [
                'amount' => (int) round($amount),
                'phone' => $phone,
                'medium' => self::MEDIUMS[$this->method],
                'userId' => $paymentId,
                'externalId' => $paymentId,
                'message' => $metadata['description'] ?? 'Paiement Reliance',
            ]);
        } catch (ConnectionException $e) {
            // La demande a pu partir : le paiement reste en attente et sera recherché par son identifiant.
            Log::warning('Fapshi : issue de la demande inconnue', ['payment_id' => $paymentId]);
            return $this->pending($paymentId);
        }

        if ($response->successful() && $response->json('transId')) {
            return $this->pending($response->json('transId'));
        }
        if ($response->clientError()) {
            Log::warning('Fapshi : demande refusée', ['payment_id' => $paymentId, 'http' => $response->status(), 'message' => $response->json('message')]);
            return ['success' => false, 'external_ref' => $paymentId, 'status' => 'failed', 'raw' => ['message' => $this->reason($response->status(), (string) $response->json('message'))]];
        }

        Log::warning('Fapshi : réponse inattendue', ['payment_id' => $paymentId, 'http' => $response->status()]);
        return $this->pending($paymentId);
    }

    /**
     * SUCCESSFUL, FAILED, EXPIRED, PENDING, ou UNKNOWN si Fapshi n'a jamais reçu la demande.
     * Une erreur de consultation n'est jamais interprétée comme un échec du paiement.
     */
    public function checkStatus(string $externalRef): array
    {
        $byPaymentId = Str::isUuid($externalRef);
        $response = $this->http()->get($byPaymentId ? "/transaction/{$externalRef}" : "/payment-status/{$externalRef}");

        if (!$response->successful()) {
            if ($response->status() !== 429) {
                Log::warning('Fapshi : statut indisponible', ['reference' => $externalRef, 'http' => $response->status()]);
            }
            return ['status' => 'PENDING', 'financial_transaction_id' => null, 'raw' => []];
        }

        $data = $byPaymentId
            ? collect($response->json())->firstWhere('externalId', $externalRef)
            : $response->json();
        if (!$data) {
            return ['status' => 'UNKNOWN', 'financial_transaction_id' => null, 'raw' => []];
        }

        return [
            'status' => $data['status'] === 'CREATED' ? 'PENDING' : $data['status'],
            'financial_transaction_id' => $data['financialTransId'] ?? null,
            'external_ref' => $data['transId'],
            'amount' => (float) $data['amount'],
            'payment_id' => $data['externalId'] ?? null,
            'raw' => $data,
        ];
    }

    public function refund(string $externalRef, float $amount): array
    {
        // Fapshi n'a pas de remboursement : il faudrait un versement depuis un service distinct.
        return ['status' => 'not_implemented'];
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.fapshi.base_url'), '/'))
            ->withHeaders(['apiuser' => (string) config('services.fapshi.api_user'), 'apikey' => (string) config('services.fapshi.api_key')])
            ->acceptJson()->connectTimeout(8)->timeout(25);
    }

    private function pending(string $reference): array
    {
        return ['success' => true, 'external_ref' => $reference, 'status' => 'pending', 'raw' => []];
    }

    private function reason(int $status, string $message): string
    {
        return $status === 400 && stripos($message, 'phone') !== false
            ? 'Ce numéro n\'est pas reconnu par MTN ou Orange. Vérifiez-le.'
            : 'Le paiement mobile est momentanément indisponible. Aucune somme n\'a été débitée.';
    }
}
