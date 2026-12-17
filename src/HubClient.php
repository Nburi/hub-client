<?php

namespace NothingToDo\HubClient;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use NothingToDo\HubClient\Jobs\SendEvents;
use Throwable;

/**
 * What the app calls: Hub::emit(), Hub::deleted(), Hub::url(), Hub::familyApps(), Hub::logoutUrl().
 *
 * Events are queued and retried with backoff – an unreachable hub never breaks the app (K2).
 * Always the full state (`upserted`) or `deleted`, never a delta (docs/protocol/events.md).
 * Everything that reads from the hub while a page is built (familyApps, logoutUrl) is cached,
 * has a short time limit and never throws: no hub, no problem.
 */
class HubClient
{
    public function url(string $path = ''): string
    {
        return rtrim((string) config('hub-client.url'), '/').($path !== '' ? '/'.ltrim($path, '/') : '');
    }

    public function configured(): bool
    {
        return filled(config('hub-client.url')) && filled(config('hub-client.app_id'));
    }

    /**
     * Report the current state of a record.
     *
     * @param  string  $resource  as declared in the manifest under events.emits (e.g. "goal")
     * @param  array<string, mixed>  $data  the shape (e.g. dated-item: title, start, …)
     * @param  int|null  $revision  must grow with every change, e.g. updated_at in ms
     * @param  Authenticatable|null  $user  owner of the record (level 3: needs a hub_sub)
     */
    public function emit(string $resource, string|int $id, array $data, ?int $revision = null, ?Authenticatable $user = null): ?array
    {
        return $this->queue($this->event("{$resource}.upserted", $resource, $id, $revision, $user, $data));
    }

    /** Report that a record is gone. */
    public function deleted(string $resource, string|int $id, ?int $revision = null, ?Authenticatable $user = null): ?array
    {
        return $this->queue($this->event("{$resource}.deleted", $resource, $id, $revision, $user));
    }

    /** @return array<string, mixed> a CloudEvents 1.0 event (structured mode) */
    public function event(string $type, string $resource, string|int $id, ?int $revision, ?Authenticatable $user, ?array $data = null): array
    {
        $event = [
            'specversion' => '1.0',
            'id' => (string) Str::ulid(),
            'source' => rtrim((string) config('app.url'), '/'),
            'type' => $type,
            'subject' => "{$resource}/{$id}",
            'time' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'revision' => $revision ?? (int) floor(microtime(true) * 1000),
        ];

        $sub = $user ? HubAccounts::subOf($user) : null;
        if ($sub !== null) {
            $event['hubuser'] = $sub;
        }

        if ($data !== null) {
            $event['datacontenttype'] = 'application/json';
            $event['data'] = $data;
        }

        return $event;
    }

    /**
     * Whether a record of this user can be reported. Level 3 (SSO configured): only users
     * who signed in through the hub once – the hub refuses events for anyone else, so they
     * aren't sent at all. Level 2 has one user, the hub fills in the owner.
     */
    public function reportsFor(?Authenticatable $user): bool
    {
        if (! $this->configured()) {
            return false;
        }

        return blank(config('hub-client.client_id')) || ($user !== null && HubAccounts::subOf($user) !== null);
    }

    // ---- sign-in, the family launcher, logout -------------------------------------------------------

    /** Whether "Mit nothing-to-do anmelden" can be offered: hub, app id and OIDC client are set and the routes are on. */
    public function signInAvailable(): bool
    {
        return $this->configured()
            && filled(config('hub-client.client_id'))
            && config('hub-client.auth_routes.enabled')
            && Route::has('hub-client.redirect');
    }

    public function dashboardUrl(): string
    {
        return $this->url('dashboard');
    }

    /** Whether this session was started by "Mit nothing-to-do anmelden" (not by the app's own login form). */
    public function signedInViaHub(): bool
    {
        return app()->bound('session') && session()->get('hub-client.sso') === true;
    }

    /**
     * The other apps of this person, for the app switcher (docs/protocol/launcher.md): `id`, `name`,
     * `short_name`, `start_url`, `icon_url`, `accent`, `accent_dark`, `current`.
     *
     * Empty without a hub, without a hub connection of this person, or when the hub can't be asked –
     * then the last known list (up to a day old) is shown instead. Cached per person for
     * `launcher.cache_seconds` (an answer "I don't know this person" only for `launcher.empty_seconds`); after a failure the hub isn't asked again for `launcher.retry_after`
     * seconds, so a down hub costs a page at most one short wait. Never throws.
     *
     * @return list<array{id: string, name: string, short_name: ?string, start_url: string, icon_url: ?string, accent: ?string, accent_dark: ?string, current: bool}>
     */
    public function familyApps(?Authenticatable $user = null): array
    {
        try {
            $user ??= auth()->user();
            $sub = $user ? HubAccounts::subOf($user) : null;

            if (! $this->configured() || $sub === null) {
                return [];
            }

            $key = $this->familyKey($sub);
            if (is_array($fresh = Cache::get($key))) {
                return $fresh;
            }

            $stale = Cache::get("{$key}:stale");
            $stale = is_array($stale) ? $stale : [];

            if (Cache::has($this->downKey())) {
                return $stale;
            }

            return $this->fetchFamilyApps($sub, $key, $stale);
        } catch (Throwable) {
            return [];
        }
    }

    /** Forget what was cached about a person's apps (after connecting or disconnecting them). */
    public function forgetFamilyApps(?string $sub): void
    {
        if ($sub !== null) {
            Cache::forget($this->familyKey($sub));
            Cache::forget($this->familyKey($sub).':stale');
        }
    }

    /**
     * Where to send the browser after the app ended its own session so the hub can end its session
     * too (OpenID Connect RP-Initiated Logout). The hub *asks* the person whether to log out there as
     * well. Null when this session didn't come from the hub, no hub is configured, or the hub can't
     * be reached – then just show your own "abgemeldet" page, the person is logged out of the app anyway.
     *
     * Call it BEFORE invalidating the session: it needs the id_token stored there at sign-in.
     */
    public function logoutUrl(?string $postLogoutRedirect = null): ?string
    {
        try {
            if (! $this->signedInViaHub() || blank(config('hub-client.client_id'))) {
                return null;
            }

            $endpoint = $this->endSessionEndpoint();
            if ($endpoint === null) {
                return null;
            }

            return $endpoint.'?'.http_build_query(array_filter([
                'client_id' => (string) config('hub-client.client_id'),
                'id_token_hint' => session()->get('hub-client.id_token'),
                'post_logout_redirect_uri' => $postLogoutRedirect
                    ?? config('hub-client.logout.post_logout_redirect')
                    ?? rtrim(url('/'), '/').'/',
            ]));
        } catch (Throwable) {
            return null;
        }
    }

    /** Level 2: the app token. Level 3 without one: a client-credentials token, cached. */
    public function bearerToken(): string
    {
        if (filled(config('hub-client.app_token'))) {
            return (string) config('hub-client.app_token');
        }

        return Cache::remember($this->tokenCacheKey(), 600, function () {
            $response = Http::asForm()->timeout(10)->post($this->url('oauth/token'), [
                'grant_type' => 'client_credentials',
                'client_id' => config('hub-client.client_id'),
                'client_secret' => config('hub-client.client_secret'),
                'scope' => 'events:publish',
            ]);

            if (! $response->successful()) {
                throw new ConnectionException("token request failed with {$response->status()}");
            }

            return (string) $response->json('access_token');
        });
    }

    public function forgetBearerToken(): void
    {
        Cache::forget($this->tokenCacheKey());
    }

    private function fetchFamilyApps(string $sub, string $key, array $stale): array
    {
        $timeout = (int) config('hub-client.launcher.timeout', 2);

        try {
            $response = Http::timeout($timeout)->connectTimeout(min(1, $timeout))
                ->withToken($this->bearerToken())
                ->acceptJson()
                ->get($this->url('api/v1/launcher'), ['hubuser' => $sub]);
        } catch (Throwable) {
            return $this->hubDown($stale);
        }

        if (in_array($response->status(), [401, 429], true) || $response->serverError()) {
            if ($response->status() === 401) {
                $this->forgetBearerToken();
            }

            return $this->hubDown($stale);
        }

        // 403/404 and the like: the hub doesn't know this person for this app (not connected there, or disconnected).
        // Nothing to show. Remembered only briefly, so a connection made a moment later shows up quickly, and it
        // replaces the last known list: that list is no longer true.
        if (! $response->successful()) {
            Cache::put($key, [], (int) config('hub-client.launcher.empty_seconds', 15));
            Cache::forget("{$key}:stale");

            return [];
        }

        $apps = $this->cleanFamilyApps((array) $response->json('apps', []));

        Cache::put($key, $apps, (int) config('hub-client.launcher.cache_seconds', 60));
        Cache::put("{$key}:stale", $apps, (int) config('hub-client.launcher.stale_seconds', 86400));

        return $apps;
    }

    /** @param  list<array<string, mixed>>  $stale */
    private function hubDown(array $stale): array
    {
        Cache::put($this->downKey(), true, (int) config('hub-client.launcher.retry_after', 60));

        return $stale;
    }

    /**
     * What the hub sends is data from other apps: keep only what can be shown safely (K5).
     *
     * @param  array<int, mixed>  $apps
     * @return list<array<string, mixed>>
     */
    private function cleanFamilyApps(array $apps): array
    {
        $hubHost = parse_url($this->url(), PHP_URL_HOST);
        $web = fn ($url) => is_string($url) && preg_match('~^https?://[^\s]+$~i', $url) === 1;
        $hex = fn ($color) => is_string($color) && preg_match('/^#[0-9A-Fa-f]{6}$/', $color) === 1 ? $color : null;
        $clean = [];

        foreach ($apps as $app) {
            if (! is_array($app) || ! is_string($app['id'] ?? null) || ! is_string($app['name'] ?? null) || ! $web($app['start_url'] ?? null)) {
                continue;
            }

            $icon = $app['icon_url'] ?? null;

            $clean[] = [
                'id' => $app['id'],
                'name' => Str::limit($app['name'], 40, ''),
                'short_name' => is_string($app['short_name'] ?? null) ? Str::limit($app['short_name'], 20, '') : null,
                'start_url' => $app['start_url'],
                // The icon is served by the hub itself; anything else isn't ours to load into a page.
                'icon_url' => $web($icon) && parse_url($icon, PHP_URL_HOST) === $hubHost ? $icon : null,
                'accent' => $hex($app['accent'] ?? null),
                'accent_dark' => $hex($app['accent_dark'] ?? null),
                'current' => ($app['current'] ?? false) === true,
            ];
        }

        return $clean;
    }

    private function endSessionEndpoint(): ?string
    {
        return Cache::remember('hub-client:end-session:'.md5($this->url()), 3600, function () {
            $response = Http::timeout(2)->connectTimeout(1)->acceptJson()->get($this->url('.well-known/openid-configuration'));
            $endpoint = $response->successful() ? $response->json('end_session_endpoint') : null;

            return is_string($endpoint) && preg_match('~^https?://[^\s]+$~i', $endpoint) === 1 ? $endpoint : null;
        });
    }

    private function familyKey(string $sub): string
    {
        return 'hub-client:family:'.md5($this->url().'|'.$sub);
    }

    private function downKey(): string
    {
        return 'hub-client:family-down:'.md5($this->url());
    }

    private function tokenCacheKey(): string
    {
        return 'hub-client:token:'.config('hub-client.client_id');
    }

    /** @return array<string, mixed>|null the queued event, null when the hub isn't configured */
    private function queue(array $event): ?array
    {
        if (! $this->configured()) {
            return null; // not connected (yet): the app simply works without the hub
        }

        if (filled(config('hub-client.client_id')) && ! isset($event['hubuser'])) {
            return null; // level 3: this user has no hub account (see reportsFor())
        }

        SendEvents::dispatch([$event])
            ->onConnection(config('hub-client.events.connection'))
            ->onQueue(config('hub-client.events.queue'))
            ->afterCommit();

        return $event;
    }
}
