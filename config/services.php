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

    // Accesso degli operatori con Google (App\Services\Accesso\AccessoGoogle).
    // Il segreto è cifrato: si scrive da Impostazioni di sistema, non a mano
    'google' => [
        'client_id' => env('GOOGLE_LOGIN_CLIENT_ID'),
        'client_secret' => env('GOOGLE_LOGIN_CLIENT_SECRET'),
        'domini' => env('GOOGLE_LOGIN_DOMAINS'),
    ],

    // Accesso degli operatori con un provider OpenID Connect (App\Services\Accesso\AccessoOidc).
    // Anche qui il segreto è cifrato. Gli host interni si ammettono solo dal .env
    'oidc' => [
        'issuer' => env('OIDC_LOGIN_ISSUER'),
        'client_id' => env('OIDC_LOGIN_CLIENT_ID'),
        'client_secret' => env('OIDC_LOGIN_CLIENT_SECRET'),
        'nome' => env('OIDC_LOGIN_NAME'),
        'host_privati' => env('OIDC_LOGIN_HOST_PRIVATI'),
        // Filtro facoltativo: gruppi ammessi (vuoto = tutti), dove leggerli e scope in più da chiedere
        'gruppi' => env('OIDC_LOGIN_GROUPS'),
        'dichiarazione_gruppi' => env('OIDC_LOGIN_GROUPS_CLAIM'),
        'scope' => env('OIDC_LOGIN_SCOPES'),
    ],

    // Webhook e azioni esterne verso la rete interna (App\Services\ApiV1\WebhookInUscita)
    'webhook' => [
        'host_privati' => env('WEBHOOK_HOST_PRIVATI'),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
