<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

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

    // Client ids aceptados como `aud` en el id_token nativo de cada
    // proveedor (login social, ver app/Auth/SocialLogin). Varios valores
    // separados por comas -- p.ej. el client id de iOS y el de Android de
    // Google. Para Apple es el Bundle ID de la app, no un Service ID.
    'google' => [
        'client_ids' => array_filter(explode(',', (string) env('GOOGLE_CLIENT_IDS', ''))),
    ],

    'apple' => [
        'client_ids' => array_filter(explode(',', (string) env('APPLE_CLIENT_IDS', ''))),
    ],

    // Adónde llegan las denuncias de mensajes y perfiles (moderación, norma 1.2 de la App Store).
    'moderation' => [
        'email' => env('MODERATION_EMAIL'),
    ],

];
