<?php

namespace NothingToDo\HubClient\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use NothingToDo\HubClient\HubAccounts;

/**
 * Base for a sink (docs/protocol/events.md §4): the hub calls
 *   PUT    {url}/{linkId}  body = CloudEvent, data = the shape → upsert()
 *   DELETE {url}/{linkId}                                       → delete()
 *
 * Register with Route::hubSink('/api/hub/sinks/agenda-entries', AgendaSink::class).
 * Store your record under $linkId and you're idempotent for free. Throw a
 * ValidationException when the data doesn't fit – the hub shows the reason to the user
 * and does not retry.
 */
abstract class SinkController
{
    /**
     * @param  array<string, mixed>  $data  the shape (e.g. dated-item)
     * @param  array<string, mixed>  $event  the whole CloudEvent (type, subject, time, …)
     */
    abstract protected function upsert(string $linkId, array $data, Model $user, array $event): void;

    /** @return bool false when there was nothing to delete (answered with 404, which is fine) */
    abstract protected function delete(string $linkId, Model $user, array $event): bool;

    public function put(Request $request, string $linkId): Response|JsonResponse
    {
        $event = $request->json()->all();

        if (! is_array($event['data'] ?? null)) {
            return response()->json(['message' => 'Das Ereignis enthält keine Daten.'], 422);
        }

        $user = $this->user($event);
        if (! $user) {
            return response()->json(['message' => 'Zu diesem Hub-Konto gibt es hier kein Konto.'], 422);
        }

        $this->upsert($linkId, $event['data'], $user, $event);

        return response()->noContent();
    }

    public function destroy(Request $request, string $linkId): Response|JsonResponse
    {
        $event = $request->json()->all();

        $user = $this->user($event);
        if (! $user) {
            return response()->json(['message' => 'Zu diesem Hub-Konto gibt es hier kein Konto.'], 422);
        }

        return $this->delete($linkId, $user, $event)
            ? response()->noContent()
            : response()->json(['message' => 'Gab es schon nicht mehr.'], 404);
    }

    /** Level 3: by `hubuser`. Level 2 (no hubuser): the one user of the app. */
    protected function user(array $event): ?Model
    {
        $sub = $event['hubuser'] ?? null;

        return is_string($sub) && $sub !== '' ? HubAccounts::findBySub($sub) : HubAccounts::singleUser();
    }
}
