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

    'twilio' => [
        'enabled' => (bool) env('PHONE_VERIFICATION_ENABLED', false),
        'simulate' => (bool) env('PHONE_VERIFICATION_SIMULATE', false),
        'account_sid' => env('TWILIO_ACCOUNT_SID'),
        'auth_token' => env('TWILIO_AUTH_TOKEN'),
        'verify_service_sid' => env('TWILIO_VERIFY_SERVICE_SID'),
    ],

    // Text messages to customers (pickup time changed). Off until SMS_ENABLED=true with a Twilio sender number.
    // Online card payment through SumUp's hosted checkout. Credentials stay here, never in the database or the browser;
    // the payment settings page (admin) chooses the mode. The public key (sup_pk_…) is not needed by the hosted checkout.
    'sumup' => [
        'base_url' => env('SUMUP_BASE_URL', 'https://api.sumup.com'),
        'live' => ['api_key' => env('SUMUP_API_KEY'), 'merchant_code' => env('SUMUP_MERCHANT_CODE')],
        'test' => ['api_key' => env('SUMUP_TEST_API_KEY'), 'merchant_code' => env('SUMUP_TEST_MERCHANT_CODE')],
    ],

    'sms' => [
        'enabled' => (bool) env('SMS_ENABLED', false),
        'from' => env('TWILIO_SMS_FROM'),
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
