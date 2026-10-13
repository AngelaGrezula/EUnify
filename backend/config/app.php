<?php
return [
    'name'     => env('APP_NAME', 'EUnify'),
    'env'      => env('APP_ENV', 'production'),
    'debug'    => (bool) env('APP_DEBUG', false),
    'url'      => env('APP_URL', 'http://localhost'),

    /*
    |---------------------------------------------------------------------
    | Application Timezone
    |---------------------------------------------------------------------
    | EUnify stores event, session, registration and survey times as MySQL
    | DATETIME columns, which carry no timezone. Those values are the
    | institution's local wall-clock time - the time printed on a poster.
    |
    | This MUST therefore match the institution's timezone. With UTC, a time
    | typed as 09:10 was stored as 09:10 but interpreted as UTC, so the browser
    | re-converted it to 17:10 local. The same mismatch also shifted every
    | now() comparison by 8 hours: grace periods, QR expiry, session windows
    | and registration windows.
    */
    'timezone' => env('APP_TIMEZONE', 'Asia/Manila'),

    'locale'          => 'en',
    'fallback_locale' => 'en',
    'faker_locale'    => 'en_PH',
    'cipher'          => 'AES-256-CBC',
    'key'             => env('APP_KEY'),
    'previous_keys'   => [],
    'maintenance'     => ['driver' => 'file'],
];
