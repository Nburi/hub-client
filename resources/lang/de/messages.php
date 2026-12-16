<?php

/*
 * Words the package shows to people (Swiss German, du-form). Publish with
 *   php artisan vendor:publish --tag=hub-client-lang
 * to change them. :app is the app's name (config app.name).
 */
return [
    // Sign in, connect, disconnect
    'sign_in' => 'Mit nothing-to-do anmelden',
    'connect' => 'Mit nothing-to-do verbinden',
    'disconnect' => 'Von nothing-to-do trennen',
    'cancelled' => 'Die Anmeldung über nothing-to-do wurde abgebrochen.',
    'failed' => 'Die Anmeldung über nothing-to-do hat nicht geklappt. Bitte versuche es noch einmal.',
    'connected' => 'nothing-to-do ist jetzt mit deinem Konto verbunden.',
    'disconnected' => 'nothing-to-do ist getrennt. Du meldest dich ab jetzt nur noch mit E-Mail und Passwort an.',
    'login_required' => 'Melde dich zuerst an, dann kannst du nothing-to-do verbinden.',
    'email_taken' => 'Zu dieser E-Mail-Adresse gibt es in :app schon ein Konto. Melde dich damit an und verbinde nothing-to-do danach in den Kontoeinstellungen.',
    'sub_taken' => 'Dieses nothing-to-do-Konto ist schon mit einem anderen Konto in :app verbunden.',
    'other_sub' => 'Dein Konto in :app ist schon mit einem anderen nothing-to-do-Konto verbunden. Trenne es zuerst.',
    'no_account' => 'Zu diesem nothing-to-do-Konto gibt es in :app noch kein Konto.',
    'not_connected' => 'Dein Konto ist gar nicht mit nothing-to-do verbunden.',
    'needs_password' => 'Lege zuerst ein Passwort fest, sonst kannst du dich nach dem Trennen nicht mehr anmelden.',
    'connected_as' => 'Verbunden mit nothing-to-do.',
    'not_connected_yet' => 'Noch nicht mit nothing-to-do verbunden.',

    // App switcher
    'family_label' => 'Deine Apps',
    'dashboard' => 'Zum Hub',
];
