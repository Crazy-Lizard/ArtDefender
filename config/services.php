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

    'rembg' => [
        // Внутренний адрес сервиса rembg в docker-compose.
        // Для запуска вне Docker укажите http://127.0.0.1:9500.
        'url' => env('REMBG_URL', 'http://rembg:8000'),
    ],

    'pollinations' => [
        // Optional secret key from https://enter.pollinations.ai/keys.
        // With a key requests go to gen.pollinations.ai and the free 45s limit is gone.
        'token' => env('POLLINATIONS_TOKEN'),
        'model' => env('POLLINATIONS_MODEL', 'black-forest-labs/flux.1-schnell'),

        // Free classic API: one image every 45 seconds per IP.
        // 46s gives a small safety margin around the server-side window.
        'free_cooldown' => env('POLLINATIONS_FREE_COOLDOWN', 46),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
