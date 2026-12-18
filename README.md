# nothing-to-do/hub-client

Bindet eine Laravel-App an den nothing-to-do hub an: **Anmelden mit nothing-to-do hub**, **Manifest**,
**Widget-Endpunkte**, **Ereignisse senden** und **Senken** (Daten aus anderen Apps annehmen).
Protokoll (v0.1) und Leitfaden für Entwickler: im Hub-Repository unter `docs/protocol/` und `docs/developers.md`.

Das Paket ist optional. Stufe 2 geht auch ohne – siehe [„Ohne Paket“](#ohne-paket-stufe-2-in-ein-paar-zeilen) unten.

**Für die Apps der Familie** (nothing-to-do, Voci, Agenda, Kalender) gilt zusätzlich der Vertrag in
[docs/family.md](../../docs/family.md) im Hub-Repository: eigenständig ohne Hub, Anmeldung über den Hub nur als Option,
App-Wechsler, Abmelden. Dieses Paket liefert dafür die Bausteine – Abschnitte 5 und 8 bis 10 unten.

> **Neu in 0.2** (Änderungen: [CHANGELOG.md](CHANGELOG.md)): Konten werden **nicht mehr über die E-Mail-Adresse** verknüpft
> (nur noch über `hub_sub`, die E-Mail nur auf Wunsch), „Verbinden“ und „Trennen“ für angemeldete Personen,
> `Hub::familyApps()`, `Hub::logoutUrl()` und kleine Blade-Bausteine. Abwärtskompatibel bis auf das Verknüpfen per E-Mail
> – wer es braucht, schaltet es ein (`HUB_LINK_BY_EMAIL=true`, siehe unten).

## App in 15 Minuten anbinden

### 1. Installieren (2 Min.)

Das Paket liegt öffentlich auf GitHub (`Nburi/hub-client`). Bis `v0.3.0` getaggt ist, nimmst du den Zweig `0.3.x` (`^0.3@dev`); danach genügt `^0.3`. In der `composer.json` deiner App:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/Nburi/hub-client" }
]
```

Als Befehl: `composer config repositories.hub vcs https://github.com/Nburi/hub-client`. Das funktioniert lokal und auf dem Server ohne weitere Zugangsdaten. Für die Entwicklung am Paket selbst
kannst du lokal stattdessen `{ "type": "path", "url": "../nothing-to-do_hub/packages/hub-client" }`
verwenden – committe das aber nicht, sonst scheitert `composer install` auf dem Server.

```bash
composer require "nothing-to-do/hub-client:^0.3@dev"   # ab v0.3.0: ^0.3
php artisan vendor:publish --tag=hub-client-config
php artisan vendor:publish --tag=hub-client-migrations
php artisan migrate
```

Die Anführungszeichen um das Paket gehören dazu: Unter Windows (`cmd`, `composer.bat`) frisst die Shell sonst das `^`, und Composer meldet „exact version match … found [dev-main, 0.1.0, 0.2.x-dev, 0.3.x-dev]“. Statt `^0.3@dev` geht dort auch `0.3.x-dev`.

Die Migrationen ergänzen `users.hub_sub` (nullable), `users.hub_password_unset` (boolean, Standard `false`) und `users.hub_logged_out_at` (nullable, ab 0.3) – nichts geht
verloren, alle sind mehrfach ausführbar. Füge die Spalten **nicht** zu `$fillable` hinzu – das Paket setzt sie selbst.
Wer von einer älteren Version kommt: `vendor:publish` und `migrate` noch einmal ausführen.

**Cache und Queue:** Der Cache (`CACHE_STORE`) muss von allen Prozessen deiner App geteilt werden (`database`, `redis` oder `file`, **nicht** `array`): Der Schutz gegen doppelte Abmelde-Tokens und der Zwischenspeicher
des App-Wechslers brauchen das. Ereignisse laufen über die Queue (`QUEUE_CONNECTION` nicht `sync`, ein Worker läuft). Alle Schlüssel der `.env` und woher die Werte kommen: [Einstellungen](../../docs/guide/settings.md).

### 2. Manifest beschreiben (5 Min.)

In `config/hub-client.php` unter `manifest` steht, was deine App anbietet. Der Hub liest es unter
`/.well-known/nothing-to-do.json` – die Route registriert das Paket. `start_url` und
`auth.redirect_uris` setzt es selbst aus `APP_URL`.

```php
'manifest' => [
    'protocol' => '0.1',
    'app' => ['id' => 'voci', 'name' => 'Voci', 'theme_color' => '#0B6F79', 'icons' => [['src' => '/icon.svg']]],
    'auth' => [   // nur für Stufe 3; das Paket setzt die Adressen nicht, solange `HUB_CLIENT_ID` fehlt, darum hier selbst
        'redirect_uris' => ['https://voci.example.ch/auth/hub/callback'],
        'post_logout_redirect_uris' => ['https://voci.example.ch/'],
    ],
    'widgets' => [[
        'id' => 'next-tests', 'type' => 'list', 'title' => 'Nächste Tests', 'sizes' => ['s', 'm'],
        'data' => ['url' => '/api/hub/widgets/next-tests', 'refresh' => 900],
        'link' => '/tests',
        'empty' => ['text' => 'Keine Tests geplant', 'action' => ['label' => 'Test planen', 'href' => '/tests/neu']],
    ]],
    'events' => [
        'emits' => [['resource' => 'goal', 'shape' => 'dated-item', 'label' => 'Voci-Tests']],
    ],
],
```

Widget-Typen und Datenformate: `docs/protocol/widgets.md` im Hub-Repository. Gültige Beispiele:
`protocol/examples/` im Hub-Repository, als Kopie auch im Paket (`resources/protocol/examples`, `NothingToDo\HubClient\Protocol::examples()`).

**Die `id`** ist dein Vorschlag (klein, ohne Leerzeichen). Der Hub übernimmt sie oder macht sie eindeutig und zeigt die endgültige beim Verbinden als `HUB_APP_ID`. Das Standard-Manifest liest sie aus `env('HUB_APP_ID')`,
und das ist vor dem ersten Verbinden leer: Trage dort selbst deinen Vorschlag ein (`HUB_APP_ID=voci`) oder lass die `id` im Manifest fest stehen wie oben.

**Stufe 3 (Anmelden über den Hub):** Der Hub legt den Anmelde-Client nur an, wenn das Manifest einen Abschnitt `auth`
(`redirect_uris`, `post_logout_redirect_uris`) enthält. Das Paket ergänzt ihn selbst erst, wenn `HUB_CLIENT_ID` gesetzt ist – die
bekommst du aber erst vom Hub. Trage `auth` darum beim ersten Verbinden selbst in `manifest` ein (wie oben);
Stufe-2-Apps lassen ihn weg und werden so nicht zu Stufe 3. Die Routen `/auth/hub/*` und die Adresse für „Überall abmelden“ (`auth.backchannel_logout_uri`)
gibt es erst, wenn `HUB_CLIENT_ID` gesetzt ist: Nach dem Eintragen der Zugangsdaten im Hub einmal **„Neu laden“** klicken, dann kennt der Hub die Adresse.

**Tests ohne Hub-Checkout:** Die Schemas des Protokolls liegen als Kopie im Paket. In den Tests deiner App:
`NothingToDo\HubClient\Protocol::schemas()` ergibt das Verzeichnis (`manifest.json`, `widget-list.json` …), `examples()` das mit den Beispiel-Manifesten.
Das Hub-Repository prüft mit einem Test, dass die Kopie dem Original entspricht.

### 3. Im Hub verbinden (2 Min.)

Im Hub unter **Apps → „Eigene App verbinden“** die Adresse deiner App eingeben. Der Hub prüft das
Manifest, schlägt die Stufe vor und zeigt **einmal** den Block für deine `.env` (alle Schritte mit den Beschriftungen des Hubs: [Im Hub verbinden](../../docs/guide/connect-in-hub.md)):

```dotenv
HUB_URL=https://hub.deine-domain.ch
HUB_APP_ID=voci
HUB_CLIENT_ID=…          # Stufe 3
HUB_CLIENT_SECRET=…      # Stufe 3
HUB_API_TOKEN=ntd_api_…  # sendet der Hub bei jedem Aufruf
HUB_APP_TOKEN=ntd_app_…  # damit meldest du Ereignisse
HUB_WEBHOOK_SECRET=whsec_…
```

Diese Werte gehören in die `.env`, **nie ins Repository**. Den Wert eines verlorenen Schlüssels zeigt der Hub nicht wieder; auf der App-Seite im Abschnitt „Zugangsdaten“ erzeugst du ihn neu.

### 4. Widget-Endpunkte (3 Min.)

Neue Laravel-Projekte (ab 11) haben keine `routes/api.php`. Lege sie an und registriere sie in `bootstrap/app.php` (`php artisan install:api` macht beides, installiert aber auch Sanctum, das du hier nicht brauchst):

```php
// bootstrap/app.php
->withRouting(
    web: __DIR__.'/../routes/web.php',
    api: __DIR__.'/../routes/api.php',   // Adressen bekommen das Präfix /api
    commands: __DIR__.'/../routes/console.php',
    health: '/up',
)
```

```php
// routes/api.php
Route::middleware('hub')->prefix('hub/widgets')->group(function () {
    Route::get('next-tests', function () {
        $tests = auth()->user()->goals()->upcoming()->limit(5)->get();

        return [
            'items' => $tests->map(fn ($goal) => [
                'id' => (string) $goal->id,
                'title' => $goal->title,
                'subtitle' => $goal->words_count.' Wörter',
                'href' => "/tests/{$goal->id}",
            ]),
            'total' => auth()->user()->goals()->upcoming()->count(),
        ];
    });
});
```

Die Middleware `hub` prüft den Aufruf (Stufe 3: JWT des Hubs über dessen Schlüssel, Stufe 2:
`HUB_API_TOKEN`) und meldet den passenden Nutzer an. Danach prüfst du Berechtigungen wie bei jedem
anderen Request – der Hub sagt nur, **wer** fragt, nicht **was** er darf.

Fehler: Validierung wie gewohnt (422, `errors.{feld}`) – der Hub zeigt sie unter dem Feld.
Erfolg einer Aktion: `{ "toast": "Gespeichert", "refresh": ["next-tests"] }`.

### 5. Anmelden mit nothing-to-do hub (1 Min., Stufe 3)

Voraussetzungen in deiner App: Die Seiten, auf die das Paket umleitet, müssen es geben – `auth_routes.login` (Standard `/login`, bei Fehlern) und `auth_routes.home` (Standard `/`, nach der Anmeldung) –, und
Laravels Middleware `auth` braucht eine Route mit dem Namen `login`, sonst wirft sie „Route [login] not defined“. Die Anmeldung läuft über den Guard `web`.

Die Routen sind schon da, sobald `HUB_CLIENT_ID` gesetzt ist: `/auth/hub/redirect` (anmelden; ab 0.3 mit `?return=/seite`: danach landet die Person dort, der Hub nutzt es für „Öffnen“), `/auth/hub/connect` (verbinden), `/auth/hub/callback`
(Rückkehr vom Hub) und `POST /auth/hub/disconnect` (trennen). Auf der Login-Seite:

```blade
@include('hub-client::sign-in')   {{-- "Mit nothing-to-do hub anmelden", nur wenn ein Hub eingerichtet ist --}}
```

Oder mit eigenem Aussehen: `@if (Hub::signInAvailable()) <a href="{{ route('hub-client.redirect') }}">Mit nothing-to-do hub anmelden</a> @endif`.
**Ohne eingerichteten Hub zeigt die App keinen Knopf und kein Wort über `HUB_URL` oder `.env`** – `signInAvailable()` ist
dafür da. Die Routen liegen unter `/auth/hub/*`, damit ein eigenes `/oauth/*` (z. B. Passport) unberührt bleibt.

**Wie das Paket Konten zuordnet** (Details und Begründung: [docs/family.md](../../docs/family.md#32-konten-verknüpfen)):

1. Gibt es schon ein Konto mit dieser `hub_sub`, ist es das.
2. Gehört die E-Mail-Adresse des Hubs zu einem anderen Konto, wird **nicht verknüpft**, sondern abgelehnt, mit dem Hinweis
   „Melde dich damit an und verbinde den nothing-to-do hub danach in den Kontoeinstellungen.“ Grund: Bei offener Registrierung
   könnte sonst jemand `opfer@…` zuerst registrieren und behielte das Passwort zu dem Konto, in dem später die Daten des
   Opfers landen.
3. Sonst wird ein neues Konto angelegt (`accounts.create`), mit bestätigter E-Mail, wenn der Hub sie bestätigt.

*Ausnahme auf Wunsch:* `HUB_LINK_BY_EMAIL=true` (oder `accounts.link_by_email`) verknüpft über die E-Mail – aber nur, wenn der
Hub die Adresse bestätigt hat **und** die Adresse des lokalen Kontos ebenfalls bestätigt ist (`email_verified_at`) und das
Konto noch keine `hub_sub` hat. Gedacht für Apps, die E-Mail-Adressen prüfen.

Wie neue Konten entstehen, bestimmst du selbst:

```php
// AppServiceProvider::boot()
HubAccounts::createUsing(fn ($hubUser) => new User([
    'name' => $hubUser->getName(),
    'email' => $hubUser->getEmail(),
    'password' => Str::password(),
]));
```

Ein Konto, das so (oder per `createUsing()` ohne Passwort) durch eine Hub-Anmeldung entsteht, bekommt vom Paket **immer** die Markierung
`hub_password_unset = true` (wenn die Spalte da ist): Die Person hat kein Passwort gewählt, also kann sie sich nicht
vom Hub trennen, bevor sie eines festgelegt hat (`HubAccounts::markPasswordSet()` danach). Auch wenn dein Creator die Markierung selbst setzt, schadet das nicht.

**Meldungen an die Person** (abgebrochen, „es gibt schon ein Konto“, verbunden, …) legt das Paket in die Session:
`status` (Text, wie in Laravel üblich) und `hub_status` (`['tone' => 'ok'|'error', 'text' => …]`). Zeige sie auf der Seite, auf der
die Person landet (`auth_routes.login` bei Fehlern beim Anmelden, `return` beim Verbinden). Die Texte stehen in
`resources/lang/{de,de_CH,en}/messages.php` (Laravel fällt von `de_CH` nicht auf `de` zurück, darum gibt es beide) und lassen sich mit
`php artisan vendor:publish --tag=hub-client-lang` ändern. Ein abgebrochenes **Verbinden** meldet sich anders als ein abgebrochenes Anmelden
(`cancelled_connect`, `failed_connect`). Die Texte folgen `app()->getLocale()`: Eine App mit deutscher Oberfläche setzt `APP_LOCALE=de` (oder `de_CH`), sonst kommen die englischen mitten in deutsche Seiten.

**Verbinden und trennen** in den Kontoeinstellungen – eine angemeldete Person verbindet ihr Konto mit dem Hub (sie beweist
damit, dass ihr das lokale Konto gehört; die E-Mail spielt keine Rolle) oder trennt es wieder:

```blade
@include('hub-client::account', ['return' => '/einstellungen', 'setPasswordUrl' => route('password.set')])
```

- **Trennen** wirkt sofort und lässt sich mit einem Klick wieder rückgängig machen (erneut verbinden); die Seite sagt das in einem Satz
  (`hub-account__note`). Es gibt bewusst keine Rückfrage. Es geht nur mit einem **eigenen Passwort**. Hub-Konten, die das Paket angelegt hat, haben ein zufälliges
  Passwort und `hub_password_unset = true`; die Seite zeigt dann „Lege zuerst ein Passwort fest“ und `setPasswordUrl`.
  Wenn die Person ein Passwort festlegt (Formular oder „Passwort vergessen“), rufst du `HubAccounts::markPasswordSet($user)`
  auf. Apps, bei denen reine Hub-Konten `password = null` haben, brauchen nichts davon; wer es anders entscheidet:
  `HubAccounts::hasPasswordUsing(fn ($user) => …)`.
- Die Routen `connect` und `disconnect` brauchen eine angemeldete Person: `auth_routes.signed_in_middleware` (Standard `['auth']`).
- „Trennen“ löst nur die Verbindung dieses Kontos zum Hub-Login. Die App bleibt im Hub verbunden; Verknüpfungen, die
  Einträge hierher schicken, melden dann im Hub „kein Konto“, bis die Person sie pausiert oder neu verbindet.

### 6. Ereignisse melden (2 Min.)

Immer den **ganzen Zustand** oder „gelöscht“, nie eine Änderung:

```php
use NothingToDo\HubClient\Facades\Hub;

// z. B. in einem Model-Observer
public function saved(Goal $goal): void
{
    Hub::emit('goal', $goal->id, [
        'title' => $goal->title,
        'start' => $goal->test_date->toDateString(),
        'all_day' => true,
        'kind' => 'exam',
        'url' => url("/tests/{$goal->id}"),
    ], revision: $goal->updated_at->getTimestampMs(), user: $goal->user);
}

public function deleted(Goal $goal): void
{
    Hub::deleted('goal', $goal->id, revision: now()->getTimestampMs(), user: $goal->user);
}
```

Ereignisse laufen über die Queue und werden bei einem Hub-Ausfall wiederholt (1 Min. … 24 Std.).
Ist der Hub nicht konfiguriert, passiert einfach nichts – deine App läuft immer weiter.
**Mit `QUEUE_CONNECTION=sync` gibt es keine Wiederholung**, dann wird ein Fehler nur geloggt.

Auf Stufe 3 wird nur für Nutzer gemeldet, die sich einmal über den Hub angemeldet haben (sie haben
eine `hub_sub`). Für alle anderen gibt `Hub::emit()` einfach `null` zurück. Mit `Hub::reportsFor($user)`
kannst du das vorher prüfen, z. B. um einen teuren Datenaufbau zu sparen.

**Bestand beim Einschalten (optional):** Ohne Snapshot kommen nach dem Einschalten einer
Verknüpfung nur Datensätze rüber, die sich danach ändern. Mit einem Snapshot-Endpunkt holt der Hub
den aktuellen Stand sofort:

```php
// config/hub-client.php → manifest.events.emits
['resource' => 'goal', 'shape' => 'dated-item', 'label' => 'Voci-Tests', 'snapshot' => '/api/hub/resources/goal'],

// routes/api.php – gleiche Middleware wie die Widgets
Route::middleware('hub')->get('/hub/resources/goal', fn (Request $request) => ['items' =>
    $request->user()->goals()->where('test_date', '>=', today())->get()->map(fn (Goal $goal) => [
        'subject' => "goal/{$goal->id}",
        'revision' => $goal->updated_at->getTimestampMs(),
        'data' => GoalShape::of($goal),   // dasselbe wie in Hub::emit()
    ]),
]);
```

### 7. Senke: Daten aus anderen Apps annehmen (optional)

```php
// routes/api.php
Route::hubSink('/api/hub/sinks/agenda-entries', AgendaSink::class);

class AgendaSink extends \NothingToDo\HubClient\Http\Controllers\SinkController
{
    protected function upsert(string $linkId, array $data, Model $user, array $event): void
    {
        $user->agendaEntries()->updateOrCreate(['hub_link_id' => $linkId], [
            'title' => $data['title'],
            'date' => $data['start'],
            'type' => ($data['kind'] ?? null) === 'exam' ? 'exam' : 'homework',
        ]);
    }

    protected function delete(string $linkId, Model $user, array $event): bool
    {
        return (bool) $user->agendaEntries()->where('hub_link_id', $linkId)->delete();
    }
}
```

Die Signatur (Standard Webhooks, `HUB_WEBHOOK_SECRET`) prüft das Paket vorher. Passen die Daten
nicht, wirf eine `ValidationException` – der Hub zeigt den Grund im Aktivitätsprotokoll und
versucht es nicht erneut.

**Der Faden:** Jede Zustellung trägt die Herkunft mit – `$event['hubsourcename']` (z. B. „Voci“),
`$event['hubsourcecolor']` und `$event['hubsourcecolordark']` (kontrastgeprüfte Akzentfarben) und
`$data['url']` (der Datensatz in der Quell-App). Speichere sie am Eintrag, wenn du die Herkunft in
deiner App zeigen willst. Gib in deinen Widget-Daten bei solchen Einträgen `'hub_link' => $linkId`
zurück, dann zeichnet der Hub den Faden auch auf dem Dashboard.

### 8. App-Wechsler: die anderen Apps der Person (optional, Stufe 2 und 3)

Ein Menü mit dem Hub-Dashboard und den anderen Apps der Person, ohne dass die Apps einander kennen (Schnittstelle:
`docs/protocol/launcher.md`). In deinem Layout, **nur für angemeldete Personen**:

```blade
@auth @include('hub-client::family-apps') @endauth
```

Das Partial ist ohne Gestaltung (Klassen `hub-family`, `hub-family__item`, `is-current`, Farben als `--hub-accent` und
`--hub-accent-dark`) – nimm es oder bau dein eigenes aus den Daten:

```php
$apps = Hub::familyApps(auth()->user());   // [['id', 'name', 'short_name', 'start_url', 'icon_url', 'accent', 'accent_dark', 'current'], …]
Hub::dashboardUrl();                        // https://hub…/dashboard
```

`familyApps()` wirft nie und wartet nie lange: **leer**, wenn kein Hub eingerichtet ist, die Person nicht mit dem Hub
verbunden ist (keine `hub_sub`) oder der Hub nichts liefert. Pro Person 5 Minuten zwischengespeichert; ist der Hub
nicht erreichbar, bleibt der **letzte bekannte Stand** (bis 24 Stunden) sichtbar, danach verschwindet der Wechsler. Nach
einem Fehler fragt das Paket 60 Sekunden lang nicht erneut (`launcher.*` in der Konfiguration). Es braucht dieselben
Zugangsdaten wie das Melden von Ereignissen.

### 9. Abmelden: erst die App, dann (auf Wunsch) der Hub

Wer sich über den Hub angemeldet hat, soll sich beim Abmelden auch im Hub abmelden **können** – auf einem gemeinsamen
Computer kommt sonst die nächste Person mit einem Klick in sein Konto. Der Hub fragt dann nach („Auch im nothing-to-do hub abmelden?“):

```php
public function destroy(Request $request)
{
    $hubLogout = Hub::logoutUrl();          // VOR dem Beenden der Sitzung: sie hält das id_token
    Auth::logout();
    $request->session()->invalidate();
    $request->session()->regenerateToken();

    return $hubLogout ? redirect()->away($hubLogout) : redirect('/');
}
```

`Hub::logoutUrl()` ist `null`, wenn die Sitzung nicht über den Hub gestartet wurde (Login mit E-Mail und Passwort),
kein Hub eingerichtet ist oder er nicht antwortet – die Person ist dann trotzdem aus der App abgemeldet (K2).
Der Hub schickt danach zu `auth.post_logout_redirect_uris` zurück; das Paket trägt die Startseite der App ein
(oder `logout.post_logout_redirect` in der Konfiguration, im Manifest deklarieren!).

#### Überall abmelden: der Hub meldet die Person auch in deiner App ab (ab 0.3)

Meldet sich jemand im Hub ab, ruft der Hub jede App an, in der die Person über ihn angemeldet war (OpenID Connect
Back-Channel Logout 1.0), und ihre Sitzungen dort enden – egal, mit welchem Session-Treiber die App läuft.
Das Paket bringt Route, Prüfung und Middleware mit. **Du musst vier Dinge tun, mehr nicht:**

1. **Version:** `composer require "nothing-to-do/hub-client:^0.3@dev"` (bis `v0.3.0` getaggt ist; danach `^0.3`, in `0.x` genau `>=0.3.0 <0.4.0`).
2. **Migration:** `php artisan vendor:publish --tag=hub-client-migrations && php artisan migrate`. Sie fügt `users.hub_logged_out_at`
   hinzu (nullable, nichts wird gelöscht, niemand wird dadurch abgemeldet). Andere Tabelle oder Spalte: `HUB_USER_MODEL` /
   `logout.backchannel.column`.
3. **Cache:** Der Replay-Schutz merkt sich jedes Abmelde-Token im Cache (`Cache::add`). Er muss von allen Prozessen der App geteilt werden
   (`database`, `redis`, `file` – nicht `array`). Und `HUB_URL` muss dem `APP_URL` des Hubs Zeichen für Zeichen gleichen, wie bei den Widgets.
4. **Im Hub neu laden:** Die App kündigt die Adresse im Manifest an (`auth.backchannel_logout_uri`, Standard
   `https://deine-app/auth/hub/backchannel-logout`). Der Hub liest sie beim nächsten Abruf des Manifests; „Neu laden“ auf der App-Seite
   im Hub macht es sofort. Bis dahin steht die App im Hub als „kann nicht vom Hub abgemeldet werden“. Die Route und die Adresse gibt es erst, wenn
   `HUB_CLIENT_ID` gesetzt ist, also nach dem ersten Verbinden: Zugangsdaten eintragen, im Hub „Neu laden“.

Auf der Seite des Hubs gehört dazu ein **Queue-Worker** (`php artisan queue:work`): Der Hub schickt die Abmelde-Aufrufe über seine Queue. Läuft dort keiner, bleibt der Aufruf liegen, deine App merkt nichts, und die Person bleibt angemeldet.

Was das Paket dafür macht – damit du weisst, was passiert, nicht, was du tun musst:

| Teil | Was |
|---|---|
| Route `POST /auth/hub/backchannel-logout` (`hub-client.backchannel_logout`) | **Ausserhalb** der `web`-Gruppe: keine Session, kein CSRF-Token. Feld `logout_token`. Antwort `200` mit `Cache-Control: no-store` (auch wenn es die Person hier nicht gibt), `400` bei einem Token, das nicht vom Hub ist, `500` wenn die Sitzungen nicht beendet werden konnten (Migration vergessen – der Hub versucht es dann erneut und zeigt der Person, wo es nicht geklappt hat) |
| Prüfung (`LogoutTokenVerifier`) | RS256-Signatur mit dem Schlüssel aus der JWKS des Hubs, `typ` = `logout+jwt`, `iss` = Hub, `aud` = `HUB_CLIENT_ID`, `iat` jünger als `logout.backchannel.max_age` (120 s), `exp`, `events` enthält `http://schemas.openid.net/event/backchannel-logout`, kein `nonce`, `sub` vorhanden, `jti` noch nie gesehen |
| `HubAccounts::endSessions($sub)` | schreibt „abgemeldet um“ in `hub_logged_out_at`, dreht das `remember_token` (Cookie „angemeldet bleiben“ wirkt nicht mehr), löscht bei `SESSION_DRIVER=database` die Zeilen der Person sofort, löst `HubUserLoggedOut` aus. Mehrfach hintereinander ist harmlos |
| Middleware `hub.session` (`EndLoggedOutSessions`) | in der `web`-Gruppe, **direkt nach der Session und vor `auth`** (das Paket setzt sie in Laravels Prioritätsliste, sonst liefe `auth` zuerst): eine Sitzung, die vor dem Abmelden begonnen hat, endet bei ihrer nächsten Anfrage; wer sich danach neu anmeldet, behält die neue Sitzung. Der Beginn einer Sitzung wird beim Anmelden vermerkt (`Login`-Event); Sitzungen von vor dem Update haben keinen Vermerk und zählen als alt |
| Manifest | `auth.backchannel_logout_uri` steht im Standard-Manifest (nur wenn `HUB_CLIENT_ID` gesetzt ist). Hast du `auth` selbst deklariert, trägt das Paket die Adresse nach, wenn du sie nicht selbst setzt |

Wenn deine App eigene Middleware-Gruppen für angemeldete Seiten hat (nicht `web`), setze `logout.backchannel.push_middleware` auf `false`
und füge `hub.session` dort ein, **nach** Session und Guard. Für einen anderen Guard: `logout.backchannel.guard`.
Aus: `HUB_BACKCHANNEL_LOGOUT=false` (dann keine Route, keine Middleware, keine Adresse im Manifest).
Was nur deine App weiss – API-Tokens widerrufen, Websockets schliessen – hängst du an das Event `NothingToDo\HubClient\Events\HubUserLoggedOut`
(`$event->user`, `$event->sub`).

Die Abmeldung gilt **pro Person**, nicht pro Browser-Sitzung (`sid`): Ein Token ohne `sub` beantwortet die App mit `400`. Der Hub schickt immer `sub`.
Das Token trägt ausserdem `signed_out_at` (wann sich die Person im Hub abgemeldet hat). Die App merkt sich diese Zeit, nicht die des Aufrufs: Eine Wiederholung, die erst nach Minuten kommt, beendet nur Sitzungen, die vorher begonnen haben.

### 10. Ohne Hub läuft alles

Sind `HUB_*` nicht gesetzt, ist das Paket unsichtbar: `Hub::signInAvailable()` ist `false`, die Partials rendern nichts,
`familyApps()` ist leer, `logoutUrl()` ist `null`, `Hub::emit()` tut nichts. Verlass dich darauf statt auf eigene
`if (config('hub-client.url'))`-Abfragen – und zeige Endnutzern nie `HUB_URL` oder `.env`.

## Ohne Paket: Stufe 2 in ein paar Zeilen

```php
// Manifest als statische Datei: public/.well-known/nothing-to-do.json

// Jeder Endpunkt, den der Hub aufruft:
abort_unless(hash_equals(env('HUB_API_TOKEN'), (string) request()->bearerToken()), 401);

// Ereignis melden:
Http::withToken(env('HUB_APP_TOKEN'))
    ->withBody(json_encode([$event]), 'application/cloudevents-batch+json')
    ->post(env('HUB_URL').'/api/v1/events');
```

## Tests

Die Tests laufen in der Testsuite des Hubs mit (`php artisan test` im Hub, Suite `HubClient`).
