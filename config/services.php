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
    'sms' => [
        'enabled' => (bool) env('SMS_ENABLED', false),
        'from' => env('TWILIO_SMS_FROM'),
    ],

    // Google reCAPTCHA v2 ("Je ne suis pas un robot") on sign-in, sign-up and forgotten password.
    // Active as soon as both keys are set (https://www.google.com/recaptcha/admin, type "v2 case à cocher").
    'recaptcha' => [
        'site_key' => env('RECAPTCHA_SITE_KEY'),
        'secret_key' => env('RECAPTCHA_SECRET_KEY'),
    ],

    // Online payment with Stripe Checkout. Off until STRIPE_ENABLED=true and both keys are set.
    'stripe' => [
        'enabled' => (bool) env('STRIPE_ENABLED', false),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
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
