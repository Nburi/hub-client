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

    // Level 3: "Mit nothing-to-do anmelden" (OpenID Connect).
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

    // Ready-made routes /auth/hub/redirect and /auth/hub/callback (level 3).
    'auth_routes' => [
        'enabled' => env('HUB_AUTH_ROUTES', true),
        'prefix' => 'auth/hub',
        'middleware' => ['web'],
        'home' => '/',
        'login' => '/login',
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
