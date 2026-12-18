<?php

namespace NothingToDo\HubClient;

use Illuminate\Support\Facades\Cache;
use NothingToDo\HubClient\Exceptions\InvalidLogoutToken;
use NothingToDo\HubClient\Facades\Hub;
use Throwable;

/**
 * Checks the Logout Token of OpenID Connect Back-Channel Logout 1.0 (section 2.6):
 *
 * - signed by the hub (RS256, key from the hub's JWKS), not expired
 * - header `typ` is `logout+jwt`, so an id_token or a widget token can never pass as one
 * - `iss` is the hub, `aud` is this app's client id
 * - `iat` is recent (config `logout.backchannel.max_age`, default 120 seconds) and `exp` is there
 * - `events` names the back-channel logout event, there is no `nonce`
 * - `sub` or `sid` is present
 * - the `jti` was not seen before (replay guard, kept in the cache until the token would be expired)
 *
 * The messages are meant for the app's log, not for the caller.
 */
class LogoutTokenVerifier
{
    public const EVENT = 'http://schemas.openid.net/event/backchannel-logout';

    public const TYPE = 'logout+jwt';

    public function __construct(private readonly HubTokenVerifier $keys) {}

    /**
     * @return array<string, mixed> the claims
     *
     * @throws InvalidLogoutToken
     */
    public function verify(string $jwt): array
    {
        try {
            $claims = $this->keys->decodeSigned($jwt, $headers);
        } catch (Throwable $e) {
            throw new InvalidLogoutToken('Not a token the hub signed: '.$e->getMessage(), previous: $e);
        }

        if (strtolower((string) ($headers['typ'] ?? '')) !== self::TYPE) {
            throw new InvalidLogoutToken('The token is not of type logout+jwt.');
        }

        if (($claims['iss'] ?? null) !== rtrim(Hub::url(), '/')) {
            throw new InvalidLogoutToken('Issuer is not the hub (HUB_URL must match the hub\'s APP_URL character for character).');
        }

        if (! in_array((string) config('hub-client.client_id'), (array) ($claims['aud'] ?? []), true)) {
            throw new InvalidLogoutToken('The token is meant for another client.');
        }

        $now = time();
        $window = (int) config('hub-client.logout.backchannel.max_age', 120);
        $issuedAt = $claims['iat'] ?? null;

        if (! is_numeric($issuedAt) || $issuedAt < $now - $window || $issuedAt > $now + 30) {
            throw new InvalidLogoutToken('The token was not issued within the last '.$window.' seconds.');
        }

        if (! is_numeric($claims['exp'] ?? null)) {
            throw new InvalidLogoutToken('The token has no exp.');
        }

        $events = (array) ($claims['events'] ?? []);
        if (! array_key_exists(self::EVENT, $events)) {
            throw new InvalidLogoutToken('The token is not a back-channel logout event.');
        }

        if (array_key_exists('nonce', $claims)) {
            throw new InvalidLogoutToken('A logout token must not have a nonce.');
        }

        if (! self::filled($claims['sub'] ?? null) && ! self::filled($claims['sid'] ?? null)) {
            throw new InvalidLogoutToken('The token names neither sub nor sid.');
        }

        $jti = $claims['jti'] ?? null;
        if (! self::filled($jti)) {
            throw new InvalidLogoutToken('The token has no jti.');
        }

        // Kept until the token would be refused anyway; add() is atomic, so a second delivery loses.
        $keep = max(60, (int) $claims['exp'] - $now + 30);
        if (! Cache::add('hub-client:logout-jti:'.hash('sha256', (string) $jti), true, $keep)) {
            throw new InvalidLogoutToken('This logout token was used before.');
        }

        return $claims;
    }

    private static function filled(mixed $value): bool
    {
        return is_string($value) && $value !== '';
    }
}
