<?php

return [
    // Double authentification (2FA) exigée des clients pour les actions financières (cahier des charges §4.1
    // et « authentification 2FA robuste »). Désactivé par défaut : à activer en production.
    'require_2fa_clients' => (bool) env('REQUIRE_2FA_CLIENTS', false),

    // Montant maximal (XAF) d'une recharge manuelle par un administrateur.
    'admin_credit_max' => (int) env('ADMIN_CREDIT_MAX', 1000000),

    // Durée maximale d'une connexion SSE (secondes) avant fermeture et reconnexion du client.
    'sse_max_seconds' => (int) env('SSE_MAX_SECONDS', 300),

    // Administrateur initial créé par AdminUserSeeder (mot de passe obligatoire hors développement).
    'admin' => [
        'email' => env('ADMIN_EMAIL'),
        'password' => env('ADMIN_PASSWORD'),
    ],

    // Mandataires de confiance (IP/CIDR séparées par des virgules, ou « * ») : voir TrustProxies.
    'trusted_proxies' => env('TRUSTED_PROXIES'),
];
