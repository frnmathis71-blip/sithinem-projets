<?php

return [
    'force_https' => (bool) env('FORCE_HTTPS', false),
    // HSTS also for the subdomains of the domain (mail.…, demo.…): each one must then answer in HTTPS.
    'hsts_include_subdomains' => (bool) env('HSTS_INCLUDE_SUBDOMAINS', true),
    // The back-office (orders, customer data, refunds) needs a confirmed two-factor authentication.
    'admin_two_factor' => (bool) env('ADMIN_REQUIRE_TWO_FACTOR', false),
    'operator' => env('LEGAL_OPERATOR'),
    'address' => env('LEGAL_ADDRESS'),
    'privacy_email' => env('LEGAL_PRIVACY_EMAIL'),
    'host' => env('LEGAL_HOST'),
    'retention' => env('LEGAL_RETENTION'),
    'siret' => env('LEGAL_SIRET'),
    'publication_director' => env('LEGAL_PUBLICATION_DIRECTOR'),
    // Automatic purge, in months: customer details on orders, then customer accounts without activity.
    'retention_orders_months' => (int) env('RETENTION_ORDERS_MONTHS', 36),
    'retention_accounts_months' => (int) env('RETENTION_ACCOUNTS_MONTHS', 36),
];
