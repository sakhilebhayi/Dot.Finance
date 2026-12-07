<?php

/*
 * Dot Connect, platform side (R-81: "Connect once. Work everywhere."). One canonical implementation, kept in InfoDot
 * at packages/dot-connect and copied into each platform with sync.sh (VERSION + MANIFEST.sha256 + a drift test),
 * exactly like dot-sso-client and dot-ui.
 *
 * With DOTCONNECT_ENABLED false (the default) nothing in this package changes the platform: every route answers 404
 * and nothing calls InfoDot. That flag is the per-platform switch and the instant rollback.
 */
return [
    'enabled' => (bool) env('DOTCONNECT_ENABLED', false),

    // This platform's key in the InfoDot registry (sheet, files, finance, ...). A pass is accepted only when it names this key.
    'platform' => env('DOTCONNECT_PLATFORM'),

    // InfoDot. The signing keys, the registry, a person's context and passes all come from here and nowhere else.
    // https is required unless the host is localhost, 127.0.0.1, ::1, *.localhost or *.test.
    'hub' => rtrim((string) env('DOTCONNECT_HUB', 'https://infodot.co.za'), '/'),

    // The secret this platform already shares with InfoDot (the same one that proves its other server to server
    // calls). It stays on the server: it is never sent to a browser and never to another platform.
    'secret' => env('DOTCONNECT_SECRET'),

    'http_timeout_seconds' => (int) env('DOTCONNECT_HTTP_TIMEOUT', 5),
    'jwks_cache_seconds' => 3600,
    'leeway_seconds' => 30,

    // A pass lives five minutes at InfoDot; anything that claims to live longer than this is refused.
    'pass_max_lifetime_seconds' => 900,

    // How long a copy of the registry is used before InfoDot is asked whether it changed.
    'registry_ttl_seconds' => 300,

    // A person's companies, roles and access: fresh for this long, then read again.
    'context_ttl_seconds' => 60,

    // When InfoDot cannot be reached, the last known answer for a person is used for at most this long. After that
    // the answer is "unknown" and the platform must refuse (fail closed). Fifteen minutes is the rule for Finance,
    // HR and Files (R-81 decision 4) and the default for everyone; a platform that holds nothing sensitive may raise it.
    'context_stale_seconds' => (int) env('DOTCONNECT_CONTEXT_STALE', 900),

    // Receive people and company changes at POST /api/connect/v1/events. InfoDot only sends to a platform it has been
    // told can receive, so this can stay on.
    'events' => (bool) env('DOTCONNECT_EVENTS', true),

    // The business a person chooses in this platform's switcher is reported to InfoDot so it follows them everywhere.
    // `routes` are the names of this platform's switch routes (empty: nothing is reported); `person` and `company`
    // are the attributes on the signed-in user and on their current team that hold the InfoDot uuids.
    'business_choice' => [
        'routes' => ['current-team.update'],
        'person' => 'infodot_user_uuid',
        'company' => 'infodot_team_uuid',
    ],

    // Requests per minute, per caller address, across the package's routes.
    'per_minute' => 600,
];
