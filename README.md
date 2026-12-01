# nothing-to-do/hub-client

Bindet eine Laravel-App an den nothing-to-do hub an: **Anmelden mit nothing-to-do**, **Manifest**,
**Widget-Endpunkte**, **Ereignisse senden** und **Senken** (Daten aus anderen Apps annehmen).
Protokoll (v0.1) und Leitfaden für Entwickler: im Hub-Repository unter `docs/protocol/` und `docs/developers.md`.

Das Paket ist optional. Stufe 2 geht auch ohne – siehe [„Ohne Paket“](#ohne-paket-stufe-2-in-ein-paar-zeilen) unten.

## App in 15 Minuten anbinden

### 1. Installieren (2 Min.)

Das Paket liegt öffentlich auf GitHub (`Nburi/hub-client`). In der `composer.json` deiner App:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/Nburi/hub-client" }
]
```

Das funktioniert lokal und auf dem Server ohne weitere Zugangsdaten. Für die Entwicklung am Paket selbst
kannst du lokal stattdessen `{ "type": "path", "url": "../nothing-to-do_hub/packages/hub-client" }`
verwenden – committe das aber nicht, sonst scheitert `composer install` auf dem Server.

```bash
composer require nothing-to-do/hub-client:^0.1
php artisan vendor:publish --tag=hub-client-config
php artisan vendor:publish --tag=hub-client-migrations
php artisan migrate
```

Die Migration ergänzt `users.hub_sub` (nullable, nichts geht verloren). Füge `hub_sub` **nicht**
zu `$fillable` hinzu – das Paket setzt es selbst.

### 2. Manifest beschreiben (5 Min.)

In `config/hub-client.php` unter `manifest` steht, was deine App anbietet. Der Hub liest es unter
`/.well-known/nothing-to-do.json` – die Route registriert das Paket. `start_url` und
`auth.redirect_uris` setzt es selbst aus `APP_URL`.

```php
'manifest' => [
    'protocol' => '0.1',
    'app' => ['id' => 'voci', 'name' => 'Voci', 'theme_color' => '#0B6F79', 'icons' => [['src' => '/icon.svg']]],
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
`protocol/examples/` im Hub-Repository.

### 3. Im Hub verbinden (2 Min.)

Im Hub unter **Apps → Eigene App verbinden** die Adresse deiner App eingeben. Der Hub prüft das
Manifest, schlägt die Stufe vor und zeigt **einmal** den Block für deine `.env`:

```dotenv
HUB_URL=https://hub.deine-domain.ch
HUB_APP_ID=voci
HUB_CLIENT_ID=…          # Stufe 3
HUB_CLIENT_SECRET=…      # Stufe 3
HUB_API_TOKEN=ntd_api_…  # sendet der Hub bei jedem Aufruf
HUB_APP_TOKEN=ntd_app_…  # damit meldest du Ereignisse
HUB_WEBHOOK_SECRET=whsec_…
```

Diese Werte gehören in die `.env`, **nie ins Repository**.

### 4. Widget-Endpunkte (3 Min.)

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

### 5. Anmelden mit nothing-to-do (1 Min., Stufe 3)

Die Routen `/auth/hub/redirect` und `/auth/hub/callback` sind schon da. Auf deiner Login-Seite:

```blade
<a href="{{ route('hub-client.redirect') }}">Mit nothing-to-do anmelden</a>
```

Beim ersten Login sucht das Paket den Nutzer über `hub_sub`, sonst über eine **bestätigte**
E-Mail-Adresse (und verknüpft das Konto), sonst legt es ein neues an. Wie neue Konten entstehen,
bestimmst du selbst:

```php
// AppServiceProvider::boot()
HubAccounts::createUsing(fn ($hubUser) => new User([
    'name' => $hubUser->getName(),
    'email' => $hubUser->getEmail(),
    'password' => Str::password(),
]));
```

Die Routen liegen unter `/auth/hub/*`, damit ein eigenes `/oauth/*` (z. B. Passport) unberührt bleibt.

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
