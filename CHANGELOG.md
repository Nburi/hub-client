# Changelog – nothing-to-do/hub-client

Versionen sind Git-Tags auf `Nburi/hub-client`. `^0.2` nimmt Korrekturen, aber keine neue Minor-Version an.

## Unreleased (0.2.1, not tagged)

Fixes from the first run with all four apps. Compatible: no key, route or class was removed.

- **Example manifest `nothing-to-do`** follows the app's real manifest (app PR #62): new widget `open`, capture fields `due` and `due_kind`, words "Deadlines", "Inbox" and "In die Inbox", `start_url` `/board`.
- **A hub-only account can no longer lock itself out when the app creates accounts itself.** `HubAccounts::createUsing()` accounts now get
  `hub_password_unset = true` from the package (if the column exists), so "disconnect" asks for a real password first.
- **`VerifyHubRequest`:** a token php-jwt cannot read (`DomainException`, `InvalidArgumentException`) is a 401, no longer a 500.
- **Words:** cancelling or failing a *connect* no longer says "Anmeldung abgebrochen" (`cancelled_connect`, `failed_connect`);
  the state after disconnecting reads "Nicht mit dem nothing-to-do hub verbunden." (was "Noch nicht …", which sounded as if something was missing);
  after "Trennen" the message ends with "Verbinden kannst du ihn jederzeit wieder.", and the account partial says that disconnecting works
  at once and is undone with one click (`hub-account__note`, `disconnect_hint`). "Passwort festlegen" comes from the language files (`set_password`)
  instead of being fixed in the partial. New locale `de_CH` (Laravel does not fall back from `de_CH` to `de`).
- **Switcher:** a good launcher answer is kept for 60 s (was 300 s), "the hub does not know this person" for 15 s (`launcher.empty_seconds`) and it
  replaces the last known list; connecting or signing in forgets the cached list at once.
- **`SendEvents`** honours `Retry-After` on 429/503 (as a minimum, at most a day).
- **`phpseclib/phpseclib: ^4.0.4`** is required: 4.0.2 and older carry three high advisories; Socialite 5.33 only allows ^4.0 anyway.
- The `widget-stat` schema accepts `{"value": null}` (nothing to count; the hub then shows the widget's empty text and action).
- **Schemas inside the package:** `resources/protocol/{schemas,examples}` and `NothingToDo\HubClient\Protocol::schemas()/examples()`, so an app's
  tests need no hub checkout next to them (the hub repository tests that the copy equals `protocol/`).
- README: when a manifest advertises `auth` (only with `HUB_CLIENT_ID`; declare it yourself for the first connect), the `de_CH` locale, the account creator marker.

- Default texts: the hub is called "nothing-to-do hub" everywhere ("Mit nothing-to-do hub anmelden", "Von nothing-to-do hub trennen",
  "Zum nothing-to-do hub", "Der nothing-to-do hub ist jetzt mit deinem Konto verbunden." …; English: "Sign in with the nothing-to-do hub").
  Decision of the owner, 2026-12-17: the app nothing-to-do and the hub no longer share a name. Compatible: only the default words changed; apps that
  published and edited `hub-client-lang` keep their own texts (nothing-to-do already used "… hub …"), and no key, route or class changed.

## 0.2.0 – 2026-12-16

Bausteine für den Familien-Vertrag ([docs/family.md](../../docs/family.md) im Hub-Repository). Abwärtskompatibel bis auf die
eine Verhaltensänderung unter „Sicherheit“.

### Sicherheit (Verhaltensänderung)
- **Konten werden nicht mehr über die E-Mail-Adresse verknüpft.** In 0.1 übernahm eine bestätigte Hub-E-Mail ein bestehendes
  lokales Konto mit derselben Adresse. Bei offener Registrierung kann jemand `opfer@…` zuerst registrieren, das Passwort
  behalten und so Zugang zu dem Konto bekommen, in dem später die Daten des Opfers landen. Jetzt: Zuordnung nur über
  `hub_sub`; gehört die Adresse einem anderen Konto, wird die Anmeldung mit einem Hinweis abgelehnt (`AccountConflict`).
- Wer die alte Verknüpfung braucht (die App prüft E-Mail-Adressen): `HUB_LINK_BY_EMAIL=true` bzw. `accounts.link_by_email`.
  Verknüpft wird dann nur, wenn der Hub **und** das lokale Konto die Adresse bestätigt haben und das Konto noch keine
  `hub_sub` hat.

### Neu
- **Verbinden und trennen:** `GET /auth/hub/connect?return=/pfad` verbindet das Hub-Konto mit dem Konto der angemeldeten
  Person (ohne E-Mail-Abgleich), `POST /auth/hub/disconnect` trennt es – nur mit eigenem Passwort. Routen sind für
  angemeldete Personen (`auth_routes.signed_in_middleware`). `HubAccounts::connect()`, `disconnect()`, `hasLocalPassword()`,
  `markPasswordSet()`, `hasPasswordUsing()`.
- **App-Wechsler:** `Hub::familyApps($user)` (zwischengespeichert, wirft nie, leer ohne Hub oder Verbindung, letzter Stand
  bei Hub-Ausfall), `Hub::dashboardUrl()`, Partial `hub-client::family-apps`.
- **Abmelden:** `Hub::logoutUrl()` für den RP-Initiated Logout des Hubs (`end_session_endpoint`), `Hub::signedInViaHub()`.
  Die Sitzung merkt sich, dass sie vom Hub kommt, und das `id_token`.
- **Ohne Hub unsichtbar:** `Hub::signInAvailable()`, Partials `hub-client::sign-in` und `hub-client::account` rendern dann nichts.
- Meldungen an die Person in `resources/lang/{de,en}`, in der Session als `status` und `hub_status`.
- Neue Spalte `users.hub_password_unset` (Migration `add_hub_password_unset_to_users_table`, optional, mehrfach ausführbar):
  markiert Konten, deren Passwort niemand gewählt hat. Neue Konten aus einem Hub-Login bekommen die bestätigte E-Mail des Hubs
  (`email_verified_at`), wenn die Spalte existiert.
- `HubAccounts::signIn()`; `resolve()` bleibt als Alias.
- `Hub::bearerToken()` (Token für Ereignisse und Launcher, vorher privat in `SendEvents`).

### Geändert
- `HubAccounts::resolve()` wirft `AccountConflict` statt einen doppelten Konto-Eintrag anzulegen bzw. an der
  Unique-Regel der Datenbank zu scheitern.
- Die Migration `add_hub_sub_to_users_table` ist mehrfach ausführbar.
- `post_logout_redirect_uris` im Standard-Manifest (stand schon in 0.1) gilt jetzt wirklich: der Hub leitet nach dem Abmelden dorthin.

## 0.1.0 – 2026-10-12

Erste Fassung: Anmelden (OIDC + PKCE), Manifest, Widget-Middleware (JWT / API-Token), Ereignisse über die Queue, Senken mit
Standard-Webhooks-Prüfung.
