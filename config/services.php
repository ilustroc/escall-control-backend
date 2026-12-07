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

    'ilovepdf' => [
        'auth_url' => env('ILOVEPDF_AUTH_URL', 'https://api.ilovepdf.com/v1/auth'),
        'start_url' => env('ILOVEPDF_START_URL', 'https://api.ilovepdf.com/v1/start/officepdf'),
        'public_key' => env('ILOVEPDF_PUBLIC_KEY'),
        'secret_key' => env('ILOVEPDF_SECRET_KEY'),
        'locked_by_server' => filter_var(env('ILOVEPDF_LOCKED_BY_SERVER', false), FILTER_VALIDATE_BOOLEAN),
        'timeout' => (int) env('ILOVEPDF_TIMEOUT', 45),
        'max_file_bytes' => (int) env('ILOVEPDF_MAX_FILE_BYTES', 15 * 1024 * 1024),
    ],

    'brevo' => [
        'api_url' => env('BREVO_API_URL', 'https://api.brevo.com/v3'),
        'api_key' => env('BREVO_API_KEY'),
        'sender_name' => env('BREVO_SENDER_NAME', 'ESCALL Control'),
        'sender_email' => env('BREVO_SENDER_EMAIL'),
        'locked_by_server' => filter_var(env('BREVO_LOCKED_BY_SERVER', false), FILTER_VALIDATE_BOOLEAN),
        'timeout' => (int) env('BREVO_TIMEOUT', 20),
    ],

];
