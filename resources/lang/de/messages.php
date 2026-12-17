<?php

/*
 * Words the package shows to people (Swiss German, du-form). Publish with
 *   php artisan vendor:publish --tag=hub-client-lang
 * to change them. :app is the app's name (config app.name).
 *
 * The hub is always called "nothing-to-do hub" (in nothing-to-do, the app, too); "nothing-to-do" alone is the app.
 */
return [
    // Sign in, connect, disconnect
    'sign_in' => 'Mit nothing-to-do hub anmelden',
    'connect' => 'Mit nothing-to-do hub verbinden',
    'disconnect' => 'Von nothing-to-do hub trennen',
    'cancelled' => 'Die Anmeldung über den nothing-to-do hub wurde abgebrochen.',
    'failed' => 'Die Anmeldung über den nothing-to-do hub hat nicht geklappt. Bitte versuche es noch einmal.',
    'cancelled_connect' => 'Das Verbinden mit dem nothing-to-do hub wurde abgebrochen. An deinem Konto hat sich nichts geändert.',
    'failed_connect' => 'Das Verbinden mit dem nothing-to-do hub hat nicht geklappt. An deinem Konto hat sich nichts geändert. Bitte versuche es noch einmal.',
    'connected' => 'Der nothing-to-do hub ist jetzt mit deinem Konto verbunden.',
    'disconnected' => 'Der nothing-to-do hub ist getrennt. Du meldest dich ab jetzt nur noch mit E-Mail und Passwort an. Verbinden kannst du ihn jederzeit wieder.',
    'login_required' => 'Melde dich zuerst an, dann kannst du den nothing-to-do hub verbinden.',
    'email_taken' => 'Zu dieser E-Mail-Adresse gibt es in :app schon ein Konto. Melde dich damit an und verbinde den nothing-to-do hub danach in den Kontoeinstellungen.',
    'sub_taken' => 'Dieses Konto im nothing-to-do hub ist schon mit einem anderen Konto in :app verbunden.',
    'other_sub' => 'Dein Konto in :app ist schon mit einem anderen Konto im nothing-to-do hub verbunden. Trenne es zuerst.',
    'no_account' => 'Zu diesem Konto im nothing-to-do hub gibt es in :app noch kein Konto.',
    'not_connected' => 'Dein Konto ist gar nicht mit dem nothing-to-do hub verbunden.',
    'needs_password' => 'Lege zuerst ein Passwort fest, sonst kannst du dich nach dem Trennen nicht mehr anmelden.',
    'connected_as' => 'Verbunden mit dem nothing-to-do hub.',
    'not_connected_yet' => 'Nicht mit dem nothing-to-do hub verbunden.',
    'disconnect_hint' => 'Das wirkt sofort. Verbinden kannst du ihn jederzeit mit einem Klick wieder.',
    'set_password' => 'Passwort festlegen',

    // App switcher
    'family_label' => 'Deine Apps',
    'dashboard' => 'Zum nothing-to-do hub',
];
