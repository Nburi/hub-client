<?php

namespace NothingToDo\HubClient;

/**
 * Standard Webhooks (https://www.standardwebhooks.com): HMAC-SHA256 over "id.timestamp.body",
 * key = base64-decoded secret after "whsec_", header "v1,<base64>" (several space-separated).
 */
class WebhookSignature
{
    public static function sign(string $secret, string $id, int|string $timestamp, string $body): string
    {
        return 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", self::key($secret), true));
    }

    public static function verify(string $secret, string $id, string $timestamp, string $body, string $header, int $tolerance = 300): bool
    {
        if ($id === '' || ! ctype_digit($timestamp) || $header === '') {
            return false;
        }

        if (abs(time() - (int) $timestamp) > $tolerance) {
            return false;
        }

        $expected = self::sign($secret, $id, $timestamp, $body);

        foreach (explode(' ', $header) as $candidate) {
            if (str_starts_with($candidate, 'v1,') && hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }

    private static function key(string $secret): string
    {
        $raw = str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret;

        return base64_decode($raw, true) ?: $raw;
    }
}
