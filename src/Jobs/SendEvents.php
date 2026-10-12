<?php

namespace NothingToDo\HubClient\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use NothingToDo\HubClient\Facades\Hub;
use RuntimeException;

/**
 * Sends a batch of CloudEvents to POST {hub}/api/v1/events.
 *
 * Hub down or 5xx → retried after 1 min, 5 min, 30 min, 2 h, 6 h, 24 h (same rhythm as the
 * hub's own deliveries). 4xx means the event itself is wrong → logged, not retried.
 * Never throws into a web request: on the sync queue a failure is only logged (K2).
 */
class SendEvents implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 7;

    /** @param list<array<string, mixed>> $events */
    public function __construct(public array $events) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 1800, 7200, 21600, 86400];
    }

    public function handle(): void
    {
        try {
            $response = Http::timeout(10)
                ->withToken($this->token())
                ->withBody(json_encode($this->events, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'application/cloudevents-batch+json')
                ->acceptJson()
                ->post(Hub::url('api/v1/events'));
        } catch (ConnectionException $e) {
            $this->retryLater("hub not reachable: {$e->getMessage()}");

            return;
        }

        if ($response->successful()) {
            return;
        }

        if ($response->status() === 401) {
            Cache::forget($this->tokenCacheKey());
        }

        if ($response->serverError() || $response->status() === 429 || $response->status() === 401) {
            $this->retryLater("hub answered {$response->status()}");

            return;
        }

        // 400/403/422: retrying won't help. Visible in the app's log with the hub's reason.
        Log::warning('nothing-to-do hub refused events', [
            'status' => $response->status(),
            'response' => $response->json() ?? $response->body(),
            'events' => array_column($this->events, 'id'),
        ]);
    }

    private function retryLater(string $reason): void
    {
        if ($this->job === null || $this->job->getConnectionName() === 'sync') {
            Log::warning("nothing-to-do hub: events not sent ({$reason}). Use a real queue so they are retried.");

            return;
        }

        if ($this->attempts() >= $this->tries) {
            $this->fail(new RuntimeException("nothing-to-do hub: giving up after {$this->tries} attempts ({$reason})"));

            return;
        }

        $this->release($this->backoff()[$this->attempts() - 1] ?? 86400);
    }

    /** Level 2: the app token. Level 3 without app token: client credentials, cached. */
    private function token(): string
    {
        if (filled(config('hub-client.app_token'))) {
            return (string) config('hub-client.app_token');
        }

        return Cache::remember($this->tokenCacheKey(), 600, function () {
            $response = Http::asForm()->timeout(10)->post(Hub::url('oauth/token'), [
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

    private function tokenCacheKey(): string
    {
        return 'hub-client:token:'.config('hub-client.client_id');
    }
}
