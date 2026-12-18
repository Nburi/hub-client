<?php

namespace NothingToDo\HubClient;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use NothingToDo\HubClient\Facades\Hub;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * Checks the JWT the hub sends with widget calls (docs/protocol/widgets.md §5): RS256 signed
 * with a key from the hub's JWKS (found via OpenID discovery, cached), iss = hub, aud = this
 * app, not expired, scope "widgets". An unknown key id refreshes the cache once (key rotation).
 */
class HubTokenVerifier
{
    /** @return array<string, mixed> the claims */
    public function verify(string $jwt): array
    {
        $claims = $this->decodeSigned($jwt);

        $expectedIssuer = rtrim(Hub::url(), '/');
        if (($claims['iss'] ?? null) !== $expectedIssuer) {
            // The token is signed by the hub's key at this point, so its issuer is safe to print.
            // Almost always a spelling difference between HUB_URL and the hub's APP_URL.
            $issuer = is_string($claims['iss'] ?? null) ? '"'.$claims['iss'].'"' : '(none)';

            throw new UnexpectedValueException(
                "Token was issued by {$issuer}, but HUB_URL is \"{$expectedIssuer}\". "
                .'They must match character for character (localhost and 127.0.0.1 are different): '
                ."set HUB_URL to the hub's APP_URL."
            );
        }

        $audience = (array) ($claims['aud'] ?? []);
        if (! in_array(config('hub-client.app_id'), $audience, true)) {
            throw new UnexpectedValueException('Token is meant for another app.');
        }

        if (! in_array('widgets', explode(' ', (string) ($claims['scope'] ?? '')), true)) {
            throw new UnexpectedValueException('Token has no widgets scope.');
        }

        return $claims;
    }

    /**
     * Signature, `exp` and `nbf` of any token the hub signed; no claim about its meaning is checked.
     * An unknown key id refreshes the cached keys once (key rotation).
     *
     * @param  array<string, mixed>|null  $headers  filled with the JOSE header (e.g. `typ`)
     * @return array<string, mixed> the claims
     */
    public function decodeSigned(string $jwt, ?array &$headers = null): array
    {
        try {
            return $this->decode($jwt, $this->keys(), $headers);
        } catch (UnexpectedValueException $e) {
            // Only an unknown key id asks the hub for its keys again – and only once in a while, so nobody can make an app
            // hammer the hub with tokens that name a key that does not exist.
            if (! str_contains($e->getMessage(), '"kid"') || ! Cache::add($this->refreshLockKey(), true, 30)) {
                throw $e;
            }

            return $this->decode($jwt, $this->keys(fresh: true), $headers);
        }
    }

    private function decode(string $jwt, array $keys, ?array &$headers = null): array
    {
        JWT::$leeway = 30;
        $header = new \stdClass;
        $claims = (array) JWT::decode($jwt, $keys, $header);
        $headers = (array) $header;

        return $claims;
    }

    /** @return array<string, \Firebase\JWT\Key> */
    private function keys(bool $fresh = false): array
    {
        $cacheKey = 'hub-client:jwks:'.md5(Hub::url());
        $ttl = (int) config('hub-client.jwks_cache', 3600);

        if ($fresh) {
            // The old keys stay in the cache until the new ones are there: a hub that is down for a moment must not take them away.
            $jwks = $this->fetchKeys();
            Cache::put($cacheKey, $jwks, $ttl);
        } else {
            $jwks = Cache::remember($cacheKey, $ttl, fn () => $this->fetchKeys());
        }

        return JWK::parseKeySet($jwks, 'RS256');
    }

    /** @return array<string, mixed> */
    private function fetchKeys(): array
    {
        try {
            $jwksUri = Http::timeout(5)->get(Hub::url('.well-known/openid-configuration'))->throw()->json('jwks_uri');

            return Http::timeout(5)->get($jwksUri)->throw()->json();
        } catch (Throwable $e) {
            throw new RuntimeException('Could not load the hub keys: '.$e->getMessage(), previous: $e);
        }
    }

    private function refreshLockKey(): string
    {
        return 'hub-client:jwks-refresh:'.md5(Hub::url());
    }
}
