<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Agrégateur de paiement NotchPay (MTN MoMo, Orange Money, carte)
    // Préproduction : le parcours de paiement se déroule en entier, sans
    // compte marchand ni argent. Voir SimulationGateway.
    'paiement_simule' => [
        'actif' => env('PAIEMENT_SIMULE', false),
        'delai_secondes' => env('PAIEMENT_SIMULE_DELAI_S', 5),
    ],

    // Prestataire d'encaissement mobile : notchpay ou fapshi. Sans effet si PAIEMENT_SIMULE est actif.
    'paiement' => ['fournisseur' => env('PAIEMENT_FOURNISSEUR', 'notchpay')],

    'fapshi' => [
        'base_url' => env('FAPSHI_BASE_URL', 'https://sandbox.fapshi.com'),
        'api_user' => env('FAPSHI_API_USER'),
        'api_key' => env('FAPSHI_API_KEY'),
        'webhook_secret' => env('FAPSHI_WEBHOOK_SECRET'), // en-tête x-wh-secret des notifications
    ],

    'notchpay' => [
        'base_url' => env('NOTCHPAY_BASE_URL', 'https://api.notchpay.co'),
        'public_key' => env('NOTCHPAY_PUBLIC_KEY'),
        'private_key' => env('NOTCHPAY_PRIVATE_KEY'),
        'hash_key' => env('NOTCHPAY_HASH_KEY'), // vérification de la signature des webhooks
    ],

    // Notifications push de l'application mobile (Expo)
    'expo_push' => [
        'url' => env('EXPO_PUSH_URL', 'https://exp.host/--/api/v2/push/send'),
    ],

    // Firebase : compte de service, en chemin de fichier ou en base64. Vide : aucun envoi.
    'fcm' => ['credentials' => env('FCM_CREDENTIALS')],

    // SMS : pilote `log` (défaut, aucun envoi) ou `http` (passerelle JSON à jeton Bearer)
    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
        'url' => env('SMS_API_URL'),
        'key' => env('SMS_API_KEY'),
        'sender' => env('SMS_SENDER', 'Reliance'),
    ],

    // Connexion par Google et Apple. Un fournisseur aux identifiants incomplets n'est pas proposé.
    'social' => [
        // Base publique des adresses de retour déclarées chez les fournisseurs.
        'callback_base' => env('SOCIAL_CALLBACK_BASE') ?: env('APP_URL'),
        // Schémas de l'application mobile (production et développement, préproduction).
        'app_schemes' => ['reliance', 'reliance-preprod'],
    ],

    // Itinéraires : OSRM auto-hébergé (deploiement/osrm.sh), prioritaire et sans coût.
    'osrm' => [
        'url' => env('OSRM_URL'),
        // OSRM suppose une circulation fluide (54 à 75 km/h mesurés en ville à Yaoundé et Douala) :
        // la durée est multipliée d'autant. À étalonner sur des trajets réels.
        'duration_factor' => env('OSRM_DURATION_FACTOR', 2),
    ],

    // À défaut d'OSRM, Google Routes. Sans l'un ni l'autre, le suivi se poursuit sans tracé.
    'google_maps' => [
        'server_key' => env('GOOGLE_MAPS_SERVER_KEY'),
        // 300 par jour : au plus 9 300 par mois, sous les 10 000 calculs gratuits.
        'routes_daily_limit' => env('GOOGLE_ROUTES_DAILY_LIMIT', 300),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
    ],

    'apple' => [
        'client_id' => env('APPLE_CLIENT_ID'), // identifiant de service (Services ID)
        'team_id' => env('APPLE_TEAM_ID'),
        'key_id' => env('APPLE_KEY_ID'),
        'private_key' => env('APPLE_PRIVATE_KEY'),
    ],

];
