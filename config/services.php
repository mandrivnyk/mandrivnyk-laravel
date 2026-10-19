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

    /*
    | P-343: Nova Poshta. The key is a secret: it is read here from the environment and nowhere else, and is
    | never printed, logged or put in a message. `fresh_days` is how long a loaded directory is offered to the
    | checkout; after it the checkout asks for plain text again (see App\Modules\Delivery\NovaPoshta\Directory).
    */
    'nova_poshta' => [
        'key' => env('NOVA_POSHTA_API_KEY'),
        'fresh_days' => 7,
    ],

    /*
    | P-376: the Telegram bot that tells the manager of a new request. Both values are secrets: they are read
    | here from the environment and nowhere else, and are never printed, logged or put in a message. Empty =
    | the channel is not configured and sends nothing (development, tests).
    */
    'telegram' => [
        'token' => env('TELEGRAM_BOT_TOKEN'),
        'chat_id' => env('TELEGRAM_CHAT_ID'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
