<?php

namespace App\Modules\Finance\Services\PaymentGateway;

class PaymentGatewayFactory
{
    /** Moyens encaissés par chaque prestataire ; le virement est confirmé par un administrateur. */
    private const METHODS = [
        'simulation' => ['momo', 'om', 'card'],
        'notchpay' => ['momo', 'om', 'card'],
        'fapshi' => ['momo', 'om'],
    ];

    /** Prestataire des nouveaux paiements. La simulation l'emporte : aucun appel ne sort alors du serveur. */
    public static function provider(): string
    {
        return config('services.paiement_simule.actif', false)
            ? 'simulation'
            : (string) config('services.paiement.fournisseur', 'notchpay');
    }

    /** @return string[] moyens proposés aux utilisateurs */
    public static function methods(): array
    {
        return [...(self::METHODS[self::provider()] ?? []), 'bank_transfer'];
    }

    /** `$provider` : celui qui a reçu le paiement, inscrit dans ses métadonnées ; à défaut, l'actuel. */
    public static function make(string $method, ?string $provider = null): PaymentGatewayInterface
    {
        if ($method === 'bank_transfer') {
            return new BankTransferGateway();
        }

        $provider ??= self::provider();
        if (!in_array($method, self::METHODS[$provider] ?? [], true)) {
            throw new \InvalidArgumentException("Méthode de paiement non supportée: {$method}");
        }

        return match ($provider) {
            'simulation' => new SimulationGateway($method),
            'fapshi' => new FapshiGateway($method),
            'notchpay' => new NotchPayGateway($method),
        };
    }
}
