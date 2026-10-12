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
        try {
            $claims = $this->decode($jwt, $this->keys());
        } catch (UnexpectedValueException $e) {
            if (! str_contains($e->getMessage(), '"kid"')) {
                throw $e;
            }
            $claims = $this->decode($jwt, $this->keys(fresh: true));
        }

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

    private function decode(string $jwt, array $keys): array
    {
        JWT::$leeway = 30;

        return (array) JWT::decode($jwt, $keys);
    }

    /** @return array<string, \Firebase\JWT\Key> */
    private function keys(bool $fresh = false): array
    {
        $cacheKey = 'hub-client:jwks:'.md5(Hub::url());

        if ($fresh) {
            Cache::forget($cacheKey);
        }

        $jwks = Cache::remember($cacheKey, (int) config('hub-client.jwks_cache', 3600), function () {
            try {
                $jwksUri = Http::timeout(5)->get(Hub::url('.well-known/openid-configuration'))->throw()->json('jwks_uri');

                return Http::timeout(5)->get($jwksUri)->throw()->json();
            } catch (Throwable $e) {
                throw new RuntimeException('Could not load the hub keys: '.$e->getMessage(), previous: $e);
            }
        });

        return JWK::parseKeySet($jwks, 'RS256');
    }
}
