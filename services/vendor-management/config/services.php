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

    'internal' => [
        'secret' => (string) env('INTERNAL_SERVICE_SECRET', ''),
    ],

    'notifications' => [
        'url' => rtrim((string) env('NOTIFICATION_SERVICE_URL', 'http://notification:8000/api'), '/'),
    ],

    'contract' => [
        'url' => rtrim((string) env('CONTRACT_SERVICE_URL', 'http://contract-management:8000/api'), '/'),
        'secret' => (string) env('INTERNAL_SERVICE_SECRET', ''),
    ],

    'ts' => [
        'inbound_key' => (string) env('TS_TO_CMS_INTEGRATION_KEY', ''),
        'outbound_key' => (string) (env('TS_INTEGRATION_KEY', '') ?: env('TS_TO_CMS_INTEGRATION_KEY', '')),
        'base_url' => rtrim((string) env('TS_BASE_URL', ''), '/'),
    ],

    'serms' => [
        'url' => rtrim((string) env('SERMS_SERVICE_URL', 'http://serms-service:8000/api'), '/'),
        'secret' => (string) (env('SERMS_INTERNAL_SECRET', '') ?: env('INTERNAL_SERVICE_SECRET', '')),
    ],

    'prs' => [
        'inbound_key' => env('PRS_TO_CMS_INTEGRATION_KEY') ?: env('CMS_PRS_INTEGRATION_KEY'),
        'outbound_key' => env('PRS_INTEGRATION_KEY') ?: env('CMS_PRS_INTEGRATION_KEY'),
        'base_url' => rtrim((string) env('PRS_BASE_URL', ''), '/'),
        'institutions_url' => env('PRS_INSTITUTIONS_URL', ''),
        'internal_secret' => env('INTERNAL_SERVICE_SECRET', ''),
    ],

];
