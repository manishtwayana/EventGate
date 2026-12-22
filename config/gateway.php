<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Private destinations
    |--------------------------------------------------------------------------
    |
    | By default, webhooks cannot be delivered to private, loopback or reserved
    | addresses (SSRF protection). Enable this only on self-hosted installs where
    | destinations live on a private network, and for the load test, which
    | delivers to a local sink. When enabled, every workspace member can make this
    | server call services on its internal network.
    |
    */

    'allow_private_destinations' => (bool) env('ALLOW_PRIVATE_DESTINATIONS', false),

    /*
    |--------------------------------------------------------------------------
    | Ingest rate limit
    |--------------------------------------------------------------------------
    |
    | Maximum webhooks accepted per source per minute (HTTP 429 beyond that).
    |
    */

    'ingest_rate_limit_per_minute' => (int) env('INGEST_RATE_LIMIT_PER_MINUTE', 6000),

    /*
    |--------------------------------------------------------------------------
    | Registration mode
    |--------------------------------------------------------------------------
    |
    | open    anyone can create an account
    | invite  only people holding a valid workspace invitation link can
    | closed  nobody can; existing users can still accept invitations
    |
    | An install without any user can always register its first account.
    |
    */

    'registration' => env('REGISTRATION_MODE', 'open'),

];
