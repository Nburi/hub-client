<?php

/*
 * nothing-to-do hub client. The values in .env come from the hub, shown once when the app
 * is connected ("Für die .env deiner App"). See the package README.
 */
return [

    // Where the hub lives, e.g. https://hub.deine-domain.ch
    'url' => env('HUB_URL'),

    // This app's id in the hub (JWT audience).
    'app_id' => env('HUB_APP_ID'),

    // Level 3: "Mit nothing-to-do hub anmelden" (OpenID Connect).
    'client_id' => env('HUB_CLIENT_ID'),
    'client_secret' => env('HUB_CLIENT_SECRET'),
    'redirect' => env('HUB_REDIRECT_URI', '/auth/hub/callback'),

    // Level 2: the token the hub sends with every call (widgets, actions, sinks).
    'api_token' => env('HUB_API_TOKEN'),

    // Sending events to the hub (level 2; level 3 may use client credentials instead).
    'app_token' => env('HUB_APP_TOKEN'),

    // Checking that sink deliveries really come from the hub (Standard Webhooks).
    'webhook_secret' => env('HUB_WEBHOOK_SECRET'),

    'users' => [
        'model' => env('HUB_USER_MODEL', 'App\\Models\\User'),
        // Column that stores the hub's user id (`sub`). Publish the migration to add it.
        'sub_column' => 'hub_sub',
        // Level 2 has exactly one user. Null = the first user in the table.
        'single_user_id' => env('HUB_USER_ID'),
    ],

    /*
     * How a hub login relates to the app's own accounts (docs/family.md → "Konten verknüpfen").
     * A hub login is matched by `hub_sub`, never by email alone: with open registration anybody could
     * register somebody else's address first and keep the password to the account their hub items land in.
     */
    'accounts' => [
        // Opt-in: a verified hub email may link to an existing, not yet linked local account whose
        // own address is verified too. Off: such a login is refused with "Melde dich damit an und
        // verbinde den nothing-to-do hub danach in den Kontoeinstellungen." Switch it on only for apps that verify emails.
        'link_by_email' => (bool) env('HUB_LINK_BY_EMAIL', false),
        // Column with the time the local address was verified (needed for link_by_email).
        'verified_at_column' => 'email_verified_at',
        // false: a hub login without a matching account is refused instead of creating one.
        'create' => true,
        // Optional boolean column (migration `add_hub_password_unset_to_users_table`): set on accounts the
        // hub created, whose password nobody chose. "Trennen" waits until the person sets one.
        'password_unset_column' => 'hub_password_unset',
    ],

    // Ready-made routes /auth/hub/redirect, /connect, /callback, /disconnect (level 3).
    'auth_routes' => [
        'enabled' => env('HUB_AUTH_ROUTES', true),
        'prefix' => 'auth/hub',
        'middleware' => ['web'],
        // connect / disconnect are only for signed-in people: add the guard your app uses, e.g. ['auth'].
        'signed_in_middleware' => ['auth'],
        'home' => '/',
        'login' => '/login',
        // Where "Trennen" goes when the form sends no `return` field.
        'after_disconnect' => '/',
    ],

    // The app switcher (Hub::familyApps(), docs/protocol/launcher.md). All in seconds.
    'launcher' => [
        'cache_seconds' => 60,
        // How long "the hub doesn't know this person" is remembered (a person who connects a moment later should see the switcher soon).
        'empty_seconds' => 15,
        // How long the last known list is still shown when the hub can't be asked.
        'stale_seconds' => 86400,
        // Time limit for asking the hub while a page is being built.
        'timeout' => 2,
        // After a failure the hub isn't asked again for this long.
        'retry_after' => 60,
    ],

    'logout' => [
        // post_logout_redirect_uri: must be declared in the manifest (auth.post_logout_redirect_uris).
        // Null = the app's start page, which the default manifest declares.
        'post_logout_redirect' => null,

        /*
         * "Überall abmelden" (OpenID Connect Back-Channel Logout 1.0). When a person signs out in the hub, the hub
         * calls this app server to server and every session of that person here ends. Needs the migration
         * `add_hub_logged_out_at_to_users_table` (php artisan vendor:publish --tag=hub-client-migrations).
         */
        'backchannel' => [
            // Off: no route, no middleware, no `backchannel_logout_uri` in the manifest.
            'enabled' => env('HUB_BACKCHANNEL_LOGOUT', true),
            // The route the hub calls (POST, outside the `web` group: no session, no CSRF). It becomes
            // `auth.backchannel_logout_uri` in the default manifest.
            'path' => 'auth/hub/backchannel-logout',
            // Column on the users table: when the hub last signed this person out everywhere.
            'column' => 'hub_logged_out_at',
            // A logout token older than this many seconds is refused.
            'max_age' => 120,
            // true: the package adds the `hub.session` middleware to the `web` group itself. false: add
            // `hub.session` to your own groups, after the session and the guard have started.
            'push_middleware' => true,
            // Guard to check; null = the default guard.
            'guard' => null,
        ],
    ],

    /*
     * The manifest served at /.well-known/nothing-to-do.json (protocol v0.1). `start_url`
     * defaults to APP_URL, `auth.redirect_uris` to the callback above when a client id is set.
     * Null switches the route off (e.g. when you host the file yourself).
     */
    'manifest' => [
        'protocol' => '0.1',
        'app' => [
            'id' => env('HUB_APP_ID'),
            'name' => env('APP_NAME', 'App'),
        ],
        'widgets' => [],
    ],

    'events' => [
        'connection' => env('HUB_EVENTS_CONNECTION'),
        'queue' => env('HUB_EVENTS_QUEUE'),
    ],

    // Seconds the hub's public keys (JWKS) are cached.
    'jwks_cache' => 3600,

    // Sink deliveries older than this are refused (replay protection).
    'webhook_tolerance' => 300,
];
