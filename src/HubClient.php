<?php

namespace NothingToDo\HubClient;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use NothingToDo\HubClient\Jobs\SendEvents;

/**
 * What the app calls: Hub::emit(), Hub::deleted(), Hub::url().
 *
 * Events are queued and retried with backoff – an unreachable hub never breaks the app (K2).
 * Always the full state (`upserted`) or `deleted`, never a delta (docs/protocol/events.md).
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
