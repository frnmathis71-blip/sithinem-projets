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

    // SMS verification of customer phone numbers (one-time codes generated and checked by the application).
    'phone_verification' => [
        'enabled' => (bool) env('PHONE_VERIFICATION_ENABLED', false),
        'simulate' => (bool) env('PHONE_VERIFICATION_SIMULATE', false),
    ],

    // Brevo (API v3): transactional e-mails and SMS. Only App\Services\BrevoService reads this block.
    'brevo' => [
        'base_url' => env('BREVO_BASE_URL', 'https://api.brevo.com/v3'),
        'api_key' => env('BREVO_API_KEY'),
        'sender_email' => env('BREVO_SENDER_EMAIL', env('MAIL_FROM_ADDRESS')),
        'sender_name' => env('BREVO_SENDER_NAME', env('MAIL_FROM_NAME', env('APP_NAME'))),
        // At most 11 letters and digits (or a number of at most 15 digits).
        'sms_sender' => env('BREVO_SMS_SENDER'),
        // Brevo template ids; an empty one keeps the application's own e-mail.
        'templates' => [
            'password_reset' => env('BREVO_TEMPLATE_PASSWORD_RESET'),
            'verify_email' => env('BREVO_TEMPLATE_VERIFY_EMAIL'),
            'email_changed' => env('BREVO_TEMPLATE_EMAIL_CHANGED'),
            'pickup_changed' => env('BREVO_TEMPLATE_PICKUP_CHANGED'),
            'order_confirmed' => env('BREVO_TEMPLATE_ORDER_CONFIRMED'),
        ],
    ],

    // Online card payment through SumUp's hosted checkout. Credentials stay here, never in the database or the browser;
    // the payment settings page (admin) chooses the mode. The public key (sup_pk_…) is not needed by the hosted checkout.
    'sumup' => [
        'base_url' => env('SUMUP_BASE_URL', 'https://api.sumup.com'),
        'live' => ['api_key' => env('SUMUP_API_KEY'), 'merchant_code' => env('SUMUP_MERCHANT_CODE')],
        'test' => ['api_key' => env('SUMUP_TEST_API_KEY'), 'merchant_code' => env('SUMUP_TEST_MERCHANT_CODE')],
    ],

    // Text messages to customers (pickup time changed). Off until SMS_ENABLED=true with Brevo SMS set up.
    'sms' => [
        'enabled' => (bool) env('SMS_ENABLED', false),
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
