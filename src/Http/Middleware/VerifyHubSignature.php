<?php

namespace NothingToDo\HubClient\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use NothingToDo\HubClient\WebhookSignature;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sink deliveries from the hub carry Standard Webhooks headers (docs/protocol/events.md §4):
 * webhook-id, webhook-timestamp, webhook-signature. Wrong signature or older than 5 minutes
 * → 401, nothing is written.
 */
class VerifyHubSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('hub-client.webhook_secret');

        $valid = $secret !== '' && WebhookSignature::verify(
            $secret,
            (string) $request->header('webhook-id'),
            (string) $request->header('webhook-timestamp'),
            $request->getContent(),
            (string) $request->header('webhook-signature'),
            (int) config('hub-client.webhook_tolerance', 300),
        );

        if (! $valid) {
            return response()->json(['message' => 'Die Signatur des Hubs stimmt nicht.'], 401);
        }

        return $next($request);
    }
}
