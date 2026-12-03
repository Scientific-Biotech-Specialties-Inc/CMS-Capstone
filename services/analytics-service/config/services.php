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

    'internal' => [
        'secret' => (string) env('INTERNAL_SERVICE_SECRET', ''),
    ],

    'contract' => [
        'url' => rtrim((string) env('CONTRACT_SERVICE_URL', 'http://contract-management:8000/api'), '/'),
    ],

    'vendor' => [
        'url' => rtrim((string) env('VENDOR_SERVICE_URL', 'http://vendor-management:8000/api'), '/'),
    ],

    'notification' => [
        'url' => rtrim((string) env('NOTIFICATION_SERVICE_URL', 'http://notification:8000/api'), '/'),
    ],

    'ai' => [
        'url' => rtrim((string) env('AI_SERVICE_URL', 'http://ai-service:8000/api'), '/'),
    ],

    'serms' => [
        'url' => rtrim((string) env('SERMS_SERVICE_URL', 'http://serms-service:8000/api'), '/'),
        'secret' => (string) (env('SERMS_INTERNAL_SECRET', '') ?: env('INTERNAL_SERVICE_SECRET', '')),
    ],

];
