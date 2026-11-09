<?php

return [
    'driver' => env('HASH_DRIVER', 'bcrypt'),

    'bcrypt' => [
        'rounds' => env('BCRYPT_ROUNDS', 12),
        // Laravel refuses by default any hash not written by itself ("$2y$"): an account whose password was
        // set from phpMyAdmin, an online generator, Node or Python ("$2a$", "$2b$", argon, MD5, plain text)
        // then turned every sign-in attempt into a 500 error. PHP's password_verify() checks the bcrypt and
        // argon variants safely, the password is rewritten in Laravel's format at the next sign-in, and any
        // other value is simply refused as a wrong password.
        'verify' => env('HASH_VERIFY', false),
        'limit' => env('BCRYPT_LIMIT', null),
    ],
];
