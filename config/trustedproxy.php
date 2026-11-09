<?php

return [
    /*
     * Reverse proxies allowed to tell the application the original scheme and visitor IP
     * (X-Forwarded-Proto / X-Forwarded-For): comma-separated IPs or CIDR ranges, or "*" to
     * trust the server calling PHP. Required behind Cloudflare, a load balancer or a host
     * that terminates HTTPS, otherwise HTTPS pages redirect to themselves forever.
     * Leave empty when PHP receives visitors directly, or IP rate limits can be bypassed.
     */
    'proxies' => env('TRUSTED_PROXIES') ?: null,
];
