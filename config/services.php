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

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Integración OCS Inventory -> ficha técnica (php artisan ocs:sync).
    // fuente: 'api' = REST oficial de OCS (/ocsapi/v1, protegida con basic
    // auth en el proxy); 'bd' = lectura directa de la base de OCS (conexión
    // 'ocs' en config/database.php), útil en local con un respaldo.
    'ocs' => [
        'fuente' => env('OCS_FUENTE', 'api'),
        'url' => env('OCS_API_URL'),
        'usuario' => env('OCS_API_USUARIO'),
        'clave' => env('OCS_API_CLAVE'),
        'timeout' => (int) env('OCS_API_TIMEOUT', 15),
        // Columna de accountinfo con el código patrimonial (campo "CodPatrimonial" de la consola).
        'campo_codigo_patrimonial' => env('OCS_CAMPO_CODIGO_PATRIMONIAL', 'fields_3'),
        // Sincronización automática cada hora (requiere schedule:run en el cron).
        'sync_programado' => (bool) env('OCS_SYNC_PROGRAMADO', false),
    ],

    // Sincronización SIGA -> GAPTI (php artisan siga:sync)
    'siga' => [
        'alert_email' => env('SIGA_SYNC_ALERT_EMAIL'),
    ],

];
