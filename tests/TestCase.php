<?php

namespace NothingToDo\HubClient\Tests;

use App\Models\User;
use Firebase\JWT\JWT;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Facades\Socialite;
use NothingToDo\HubClient\HubClientServiceProvider;
use phpseclib4\Crypt\RSA;

/**
 * Runs the package inside the hub's Laravel app, configured like an app connected to
 * a hub at https://hub.example.test (the provider is registered here only – the hub itself
 * does not load it, see composer.json → dont-discover).
 */
abstract class TestCase extends \Tests\TestCase
{
    use RefreshDatabase;

    protected const HUB = 'https://hub.example.test';

    /** @var array{private: string, kid: string} */
    private array $keyPair;

    private array $jwks = [];

    private bool $jwksFaked = false;

    /** A test sets this to make the hub's key endpoints fail. */
    protected bool $hubKeysDown = false;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://voci.example.test',
            'hub-client.url' => self::HUB,
            'hub-client.app_id' => 'voci',
            'hub-client.client_id' => 'client-123',
            'hub-client.client_secret' => 'secret-456',
            'hub-client.api_token' => 'ntd_api_level-two-token-1234567890',
            'hub-client.app_token' => 'ntd_app_events-token',
            'hub-client.webhook_secret' => 'whsec_'.base64_encode(str_repeat('k', 32)),
            'hub-client.users.model' => User::class,
            'hub-client.manifest' => [
                'protocol' => '0.1',
                'app' => ['id' => 'voci', 'name' => 'Voci', 'theme_color' => '#0B6F79'],
                'widgets' => [[
                    'id' => 'next-tests', 'type' => 'list', 'title' => 'Nächste Tests', 'sizes' => ['s'],
                    'data' => ['url' => '/api/hub/widgets/next-tests'],
                    'empty' => ['text' => 'Keine Tests geplant'],
                ]],
            ],
        ]);

        $this->app['url']->forceRootUrl('https://voci.example.test');
        $this->app['url']->forceScheme('https');
        $this->app->register(HubClientServiceProvider::class);
        $this->app['router']->getRoutes()->refreshNameLookups();

        foreach ([
            '2026_10_12_000000_add_hub_sub_to_users_table',
            '2026_12_16_000000_add_hub_password_unset_to_users_table',
            '2026_12_18_000000_add_hub_logged_out_at_to_users_table',
        ] as $migration) {
            (require __DIR__."/../database/migrations/{$migration}.php")->up();
        }

        // Nothing leaks between tests: caches (family apps, discovery, tokens) start empty.
        Cache::flush();
    }

    /** What the hub answers when the person comes back from "Mit nothing-to-do hub anmelden". */
    protected function fakeHubLogin(array $userinfo, string $idToken = 'id.token.sig'): void
    {
        $stack = HandlerStack::create(new MockHandler([
            new GuzzleResponse(200, [], json_encode(['access_token' => 'at', 'token_type' => 'Bearer', 'expires_in' => 900, 'id_token' => $idToken])),
            new GuzzleResponse(200, [], json_encode($userinfo)),
        ]));

        Socialite::driver('nothing-to-do')->setHttpClient(new GuzzleClient(['handler' => $stack]));
    }

    /** Start the sign-in (or connect) and return the `state` the hub would send back. */
    protected function startHubLogin(string $path = '/auth/hub/redirect'): string
    {
        $this->get($path)->assertRedirect();

        return (string) session('state');
    }

    protected function hubUserinfo(string $sub = '42', string $email = 'robin@example.test', bool $verified = true, string $name = 'Robin'): array
    {
        return ['sub' => $sub, 'name' => $name, 'email' => $email, 'email_verified' => $verified];
    }

    /** A key pair standing in for the hub's signing key, published as JWKS via faked HTTP. */
    protected function fakeHubKeys(string $kid = 'hub-key-1', bool $another = false): void
    {
        // phpseclib instead of openssl_pkey_new(): works on Windows without an openssl.cnf.
        // Generated once per test run: creating a 2048-bit key in PHP takes seconds, and no test depends on a fresh one.
        // `$another` asks for a different pair, for a test that needs a token signed by a key the hub does not publish.
        static $generated = null;
        $make = function () {
            $key = RSA::createKey(2048);

            return [$key->toString('PKCS8'), json_decode($key->getPublicKey()->toString('JWK'), true)['keys'][0]];
        };
        $generated ??= $make();
        [$private, $jwk] = $another ? $make() : $generated;

        $this->keyPair = ['private' => $private, 'kid' => $kid];
        $this->jwks = ['keys' => [$jwk + ['alg' => 'RS256', 'use' => 'sig', 'kid' => $kid]]];

        if (! $this->jwksFaked) {
            $this->jwksFaked = true;
            Http::fake([
                self::HUB.'/.well-known/openid-configuration' => fn () => $this->hubKeysDown ? Http::response('', 503) : Http::response(['jwks_uri' => self::HUB.'/oauth/jwks']),
                self::HUB.'/oauth/jwks' => fn () => $this->hubKeysDown ? Http::response('', 503) : Http::response($this->jwks),
            ]);
        }
    }

    /** A Logout Token as the hub issues it (OpenID Connect Back-Channel Logout 1.0, auth.md "Überall abmelden"). */
    protected function logoutJwt(array $claims = [], array $header = [], ?string $kid = null): string
    {
        $claims += [
            'iss' => self::HUB,
            'aud' => 'client-123',
            'sub' => '42',
            'iat' => time(),
            'exp' => time() + 120,
            'jti' => bin2hex(random_bytes(8)),
            'events' => ['http://schemas.openid.net/event/backchannel-logout' => new \stdClass],
        ];

        // A claim set to false is left out, so a test can send a token without it.
        $claims = array_filter($claims, fn ($value) => $value !== false);

        return JWT::encode($claims, $this->keyPair['private'], 'RS256', $kid ?? $this->keyPair['kid'], $header + ['typ' => 'logout+jwt']);
    }

    /** A widget JWT as the hub issues it (widgets.md §5). */
    protected function hubJwt(array $claims = [], ?string $kid = null): string
    {
        return JWT::encode($claims + [
            'iss' => self::HUB,
            'aud' => 'voci',
            'sub' => '42',
            'scope' => 'widgets',
            'iat' => time(),
            'exp' => time() + 60,
            'jti' => bin2hex(random_bytes(8)),
        ], $this->keyPair['private'], 'RS256', $kid ?? $this->keyPair['kid']);
    }
}
