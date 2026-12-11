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

    'graffiti_model' => [
        // Локальный сервис дообученной модели (docker/graffiti-model).
        'url' => env('GRAFFITI_MODEL_URL', 'http://graffiti-model:8000'),

        // [30] env() возвращает строку, поэтому "false" из .env было бы
        // truthy-значением. FILTER_VALIDATE_BOOLEAN корректно понимает
        // false/0/off/no и true/1/on/yes.
        'enabled' => filter_var(env('GRAFFITI_MODEL_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

        // Долгий таймаут: первый запрос скачивает базовые веса и грузит SD 1.5
        // в память, а на CPU генерация может занимать минуты.
        'timeout' => env('GRAFFITI_MODEL_TIMEOUT', 840),

        // Отдельная очередь, чтобы долгая локальная генерация не блокировала
        // быстрые API-запросы.
        'queue' => env('GRAFFITI_MODEL_QUEUE', 'graffiti'),

        // Имя фактической модели для поля ai_arts.model.
        'name' => env('GRAFFITI_MODEL_NAME', 'graffiti-lora'),

        // Необязательный общий секрет для /generate и /warmup.
        'token' => env('GRAFFITI_MODEL_TOKEN'),

        // SD 1.5 native resolution. Можно поднять через .env, но на CPU
        // 768/1024 заметно медленнее.
        'width' => env('GRAFFITI_MODEL_WIDTH', 512),
        'height' => env('GRAFFITI_MODEL_HEIGHT', 512),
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
