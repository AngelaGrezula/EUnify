<?php

/*
|------------------------------------------------------------------------------
| EUnify MAIL CONFIGURATION
|------------------------------------------------------------------------------
|
| Laravel's standard config/mail.php. This file did not exist, which is why
| nothing could be emailed: config('mail.default') was null, so the verification
| codes for activation, password reset and guest access had nowhere to go and
| were handed back to the client instead.
|
| TWO DELIBERATE DEPARTURES FROM THE SHIPPED DEFAULTS, both for the same reason:
| the `log` transport writes the WHOLE rendered email - verification code and
| all - into storage/logs/laravel.log, and a one-time code must never be
| readable from a log file.
|
|   1. 'default' is `smtp`, not `log`. An unconfigured server therefore FAILS to
|      send, loudly and safely, instead of quietly writing codes to disk.
|   2. `log` has been removed from the `failover` chain, where it would have
|      caught every SMTP failure and written the code to disk anyway.
|
| App\Services\Mail\CodeDeliveryService refuses the `log` transport outright,
| so neither of these can be undone by an .env edit alone.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. All additional mailers can be configured within the
    | "mailers" array. Examples of each type of mailer are provided.
    |
    */

    'default' => env('MAIL_MAILER', 'smtp'),   // NOT 'log' - see the note above

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Several examples have been configured for
    | you and you are free to add your own as your application requires.
    |
    | Laravel supports a variety of mail "transport" drivers that can be used
    | when delivering an email. You may specify which one you're using for
    | your mailers below. You may also add additional mailers if needed.
    |
    | Supported: "smtp", "sendmail", "mailgun", "ses", "ses-v2",
    |            "postmark", "resend", "log", "array",
    |            "failover", "roundrobin"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        'failover' => [
            'transport' => 'failover',
            'mailers' => [
                // `log` was removed from this chain: as the fallback it would
                // have turned every SMTP outage into a verification code
                // written to storage/logs. Add a SECOND REAL provider here if
                // you want failover; falling back to disk is not failover.
                'smtp',
            ],
            'retry_after' => 60,
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
            'retry_after' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all emails sent by your application to be sent from
    | the same address. Here you may specify a name and address that is
    | used globally for all emails that are sent by your application.
    |
    */

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'no-reply@mseuf.edu.ph'),
        'name' => env('MAIL_FROM_NAME', env('APP_NAME', 'EUnify')),
    ],

];
