<?php

/*
 * Signalement des erreurs à Sentry. Sans SENTRY_LARAVEL_DSN, rien n'est envoyé.
 * Les données personnelles sont écartées ici et dans App\Support\SentryFilter.
 */
return [
    'dsn' => env('SENTRY_LARAVEL_DSN'),
    'environment' => env('SENTRY_ENVIRONMENT'),
    'release' => env('SENTRY_RELEASE'),
    'sample_rate' => 1.0,
    // Part des requêtes dont la durée est détaillée ; 1.0 en local.
    'traces_sample_rate' => (float) env('SENTRY_TRACES_SAMPLE_RATE', 0.1),
    'profiles_sample_rate' => null,
    // Journaux à partir du niveau « warning » (canal sentry_logs, config/logging.php).
    'enable_logs' => (bool) env('SENTRY_LARAVEL_DSN'),
    'logs_channel_level' => 'warning',
    'enable_metrics' => false,
    'send_default_pii' => false,
    'max_request_body_size' => 'none',
    'before_send' => [App\Support\SentryFilter::class, 'beforeSend'],
    'before_send_transaction' => [App\Support\SentryFilter::class, 'beforeSendTransaction'],
    'before_send_log' => [App\Support\SentryFilter::class, 'beforeSendLog'],

    // Journaux, cache, appels sortants et courriels peuvent contenir adresses, numéros ou positions.
    'breadcrumbs' => [
        'logs' => false,
        'cache' => false,
        'livewire' => false,
        'sql_queries' => true,
        'sql_bindings' => false,
        'queue_info' => true,
        'command_info' => false,
        'http_client_requests' => false,
        'notifications' => false,
    ],

    'tracing' => [
        'queue_job_transactions' => true,
        'queue_jobs' => true,
        'sql_queries' => true,
        'sql_bindings' => false,
        'sql_origin' => true,
        'views' => true,
        'livewire' => false,
        // Les adresses appelées portent des positions (OSRM) ; les clés de cache, des identités.
        'http_client_requests' => false,
        'cache' => false,
        'redis_commands' => false,
        'notifications' => false,
        'missing_routes' => false,
        'continue_after_response' => true,
        'default_integrations' => true,
    ],
];
