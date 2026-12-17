<?php

namespace NothingToDo\HubClient\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use NothingToDo\HubClient\Facades\Hub;
use RuntimeException;

/**
 * Sends a batch of CloudEvents to POST {hub}/api/v1/events.
 *
 * Hub down or 5xx → retried after 1 min, 5 min, 30 min, 2 h, 6 h, 24 h (same rhythm as the
 * hub's own deliveries); when the hub says how long to wait (`Retry-After` on 429/503), at least that long.
 * 4xx means the event itself is wrong → logged, not retried.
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
                ->withToken(Hub::bearerToken())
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
            Hub::forgetBearerToken();
        }

        if ($response->serverError() || $response->status() === 429 || $response->status() === 401) {
            $this->retryLater("hub answered {$response->status()}", self::retryAfter($response->header('Retry-After')));

            return;
        }

        // 400/403/422: retrying won't help. Visible in the app's log with the hub's reason.
        Log::warning('nothing-to-do hub refused events', [
            'status' => $response->status(),
            'response' => $response->json() ?? $response->body(),
            'events' => array_column($this->events, 'id'),
        ]);
    }

    /** `Retry-After` is a number of seconds or a date; null when absent or unreadable. At most a day. */
    private static function retryAfter(?string $header): ?int
    {
        $header = trim((string) $header);
        if ($header === '') {
            return null;
        }

        $seconds = ctype_digit($header) ? (int) $header : ((($at = strtotime($header)) !== false) ? $at - time() : null);

        return $seconds === null ? null : max(0, min($seconds, 86400));
    }

    private function retryLater(string $reason, ?int $atLeast = null): void
    {
        if ($this->job === null || $this->job->getConnectionName() === 'sync') {
            Log::warning("nothing-to-do hub: events not sent ({$reason}). Use a real queue so they are retried.");

            return;
        }

        if ($this->attempts() >= $this->tries) {
            $this->fail(new RuntimeException("nothing-to-do hub: giving up after {$this->tries} attempts ({$reason})"));

            return;
        }

        $this->release(max($this->backoff()[$this->attempts() - 1] ?? 86400, $atLeast ?? 0));
    }
}
