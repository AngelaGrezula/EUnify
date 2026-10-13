<?php
/**
 * EUnify application configuration.
 * Every value here corresponds to a documented design decision.
 */
return [
    // Replaces the access restriction that SSO used to enforce (Decision in §1.4).
    // SUPERSEDED by the accepted_email_domains table, which an administrator
    // manages from Presets. Retained only as the value seeded into that table on
    // a fresh install, so an existing environment keeps its current behaviour.
    // Nothing in application logic reads this for validation any more.
    'institutional_domain'   => env('EUNIFY_INSTITUTIONAL_DOMAIN', 'mseuf.edu.ph'),

    // Short access token + rotating refresh token (Decision A7).
    'access_token_minutes'   => (int) env('EUNIFY_ACCESS_TOKEN_MINUTES', 15),
    'refresh_token_days'     => (int) env('EUNIFY_REFRESH_TOKEN_DAYS', 30),

    // Rotating QR (Decision A21/A22). Never static.
    'qr_rotation_seconds'    => (int) env('EUNIFY_QR_ROTATION_SECONDS', 60),
    'qr_skew_grace_seconds'  => (int) env('EUNIFY_QR_SKEW_GRACE_SECONDS', 10),

    // GPS drift allowance for optional geofence validation (Decision A23).
    'gps_tolerance_meters'   => (int) env('EUNIFY_GPS_TOLERANCE_METERS', 25),
    'gps_max_accuracy_meters'=> 100,

    'max_upload_mb'          => (int) env('EUNIFY_MAX_UPLOAD_MB', 10),
    /**
     * PRESET SURVEY CATEGORIES.
     *
     * A fixed, application-owned vocabulary rather than a managed table: these
     * six labels do not vary per event, and a lookup table would add a join and
     * an admin screen for values that never change. The order here IS the
     * display order, and it is what category_order stores.
     */
    'survey_categories' => [
        'Venue', 'Speaker', 'Program / Content', 'Organization', 'Facilities', 'Overall Event',
    ],

    /**
     * HOW LONG A VERIFIED GUEST SESSION LASTS, IN HOURS.
     *
     * A guest token is a Sanctum personal access token, and sanctum.expiration
     * applies to every token that does not carry an expiry of its own. That
     * value is 15 MINUTES, which is correct for a university ACCESS token
     * because the university client renews it silently against our own rotating
     * refresh-token table.
     *
     * A GUEST HAS NO REFRESH TOKEN AND NO REFRESH ENDPOINT. Inheriting the
     * 15-minute expiry therefore signed a guest out a quarter of an hour after
     * verifying, with no way back except requesting a new one-time code by
     * email - in the middle of the event they are attending. Giving the guest
     * token an explicit lifetime is what separates the two, so changing the
     * university access-token window can no longer silently change the guest
     * session.
     *
     * It remains BOUNDED, and none of the security properties change: the token
     * is still random, still stored hashed, still scoped by the 'guest' ability,
     * still revoked on sign-out, and still obtainable only with a one-time code.
     */
    'guest_session_hours' => (int) env('EUNIFY_GUEST_SESSION_HOURS', 12),

    /** Rating scales a question may use. Deliberately closed - no 1-73. */
    'rating_scales' => [5, 10],

    /** Scale assumed for a Rating question created before scales existed. */
    'default_rating_scale' => 5,

    'allowed_mimes' => [
        'poster'                    => ['image/png', 'image/jpeg'],
        // Certificate backgrounds are images for the same reason posters are:
        // the generator composites text over them.
        'certificate_template'      => ['image/png', 'image/jpeg'],
        'budget_document'           => ['application/pdf','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','application/vnd.openxmlformats-officedocument.wordprocessingml.document','text/csv','application/vnd.ms-excel'],
        'online_attendance_report'  => ['application/pdf','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','text/csv','application/vnd.ms-excel'],
        'general'                   => ['application/pdf','image/png','image/jpeg','application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    ],

    /**
     * GOOGLE GEMINI API — AI-assisted narrative summarization (Sprint 4).
     *
     * A third-party service, called ONLY from the backend. The key is read from
     * the server environment and is never sent to the web or mobile client.
     * With no key set, reporting still works end to end: the organizer writes
     * the narrative by hand and the "Generate draft" action explains why it is
     * unavailable.
     *
     * The model is configurable because Google retires models over time; set
     * GEMINI_MODEL to a current stable model ID if the default is retired.
     */
    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model'   => env('GEMINI_MODEL', 'gemini-3.5-flash'),
        'timeout' => (int) env('GEMINI_TIMEOUT', 30),

        // Sampling (temperature / topP / topK) is deliberately NOT configured:
        // the Gemini 3.x defaults are used. Factual output comes from the
        // system instruction, the structured facts, the numeric check and the
        // organizer's review.
        //
        // thinking_level: unset by default, so the configured model uses its
        // own default thinking behaviour and no thinking configuration is sent.
        // If set (e.g. GEMINI_THINKING_LEVEL=low), it is sent as Google's REST
        // schema requires: generationConfig.thinkingConfig.thinkingLevel.
        // max_output_tokens is a CEILING that prevents truncation, not a
        // target length.
        'thinking_level'     => env('GEMINI_THINKING_LEVEL', ''),
        'max_output_tokens'  => (int) env('GEMINI_MAX_OUTPUT_TOKENS', 8000),

        // Optional path to a CA bundle (cacert.pem). Only needed where PHP has
        // no CA bundle of its own - the usual cause of "could not be reached"
        // on a local XAMPP/Laragon install. Certificate verification is never
        // switched off; this points it at a bundle it can use.
        'ca_bundle' => env('GEMINI_CA_BUNDLE'),
    ],
];
