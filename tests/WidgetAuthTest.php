<?php

namespace NothingToDo\HubClient\Tests;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use NothingToDo\HubClient\HubTokenVerifier;
use UnexpectedValueException;

/** The `hub` middleware in front of widget endpoints (widgets.md §5). */
class WidgetAuthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('hub')->get('/api/hub/widgets/whoami', fn () => ['user' => auth()->user()->email]);
    }

    public function test_level_three_jwt_resolves_the_user_by_sub(): void
    {
        $this->fakeHubKeys();
        User::factory()->create(['email' => 'robin@example.test', 'hub_sub' => '42']);

        $this->withToken($this->hubJwt())->getJson('/api/hub/widgets/whoami')
            ->assertOk()
            ->assertJson(['user' => 'robin@example.test']);
    }

    public function test_jwt_checks(): void
    {
        $this->fakeHubKeys();
        User::factory()->create(['hub_sub' => '42']);

        $cases = [
            'other app' => $this->hubJwt(['aud' => 'nothing-to-do']),
            'other issuer' => $this->hubJwt(['iss' => 'https://evil.example.test']),
            'expired' => $this->hubJwt(['exp' => time() - 120, 'iat' => time() - 180]),
            'no widgets scope' => $this->hubJwt(['scope' => 'openid']),
        ];

        foreach ($cases as $name => $token) {
            $this->withToken($token)->getJson('/api/hub/widgets/whoami')->assertUnauthorized();
        }

        // Signed with a different key under the right kid.
        $valid = $this->hubJwt();
        $this->fakeHubKeys(another: true);
        cache()->flush();
        $this->withToken($valid)->getJson('/api/hub/widgets/whoami')->assertUnauthorized();
    }

    public function test_issuer_mismatch_names_both_addresses_and_the_fix(): void
    {
        $this->fakeHubKeys();

        // The classic local trap: the hub signs as 127.0.0.1, the app is configured with localhost.
        $message = $this->verifierError($this->hubJwt(['iss' => 'http://127.0.0.1:8000']));

        $this->assertStringContainsString('"http://127.0.0.1:8000"', $message);
        $this->assertStringContainsString('HUB_URL is "'.self::HUB.'"', $message);
        $this->assertStringContainsString('localhost and 127.0.0.1 are different', $message);
    }

    public function test_issuer_mismatch_copes_with_a_token_without_issuer(): void
    {
        $this->fakeHubKeys();

        $this->assertStringContainsString('issued by (none)', $this->verifierError($this->hubJwt(['iss' => null])));
    }

    public function test_unknown_hub_account_gets_a_clear_403(): void
    {
        $this->fakeHubKeys();

        $this->withToken($this->hubJwt(['sub' => '999']))->getJson('/api/hub/widgets/whoami')
            ->assertForbidden()
            ->assertJsonPath('message', 'This hub account is not linked here yet. Open the app once and sign in with the nothing-to-do hub.');
    }

    public function test_refusals_explain_themselves_in_english(): void
    {
        // No token at all.
        $this->getJson('/api/hub/widgets/whoami')
            ->assertUnauthorized()->assertJsonPath('message', 'No access token from the hub.');

        // A JWT that fails a check.
        $this->fakeHubKeys();
        $this->withToken($this->hubJwt(['aud' => 'nothing-to-do']))->getJson('/api/hub/widgets/whoami')
            ->assertUnauthorized()->assertJsonPath('message', 'The access token from the hub is invalid.');

        // Level 2 with a wrong API token, then with the right one but no account yet.
        $this->withToken('wrong')->getJson('/api/hub/widgets/whoami')
            ->assertUnauthorized()->assertJsonPath('message', 'The API token does not match.');
        $this->withToken('ntd_api_level-two-token-1234567890')->getJson('/api/hub/widgets/whoami')
            ->assertForbidden()->assertJsonPath('message', 'There is no account here yet.');
    }

    public function test_an_unreachable_hub_answers_503(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $this->withToken('aaa.bbb.ccc')->getJson('/api/hub/widgets/whoami')
            ->assertStatus(503)->assertJsonPath('message', 'The hub is not reachable right now.');
    }

    public function test_a_rotated_key_is_picked_up(): void
    {
        $this->fakeHubKeys('old-key');
        User::factory()->create(['hub_sub' => '42']);
        $this->withToken($this->hubJwt())->getJson('/api/hub/widgets/whoami')->assertOk();

        // The hub rotates its key; the cached JWKS doesn't know the new kid yet.
        $this->fakeHubKeys('new-key');
        $this->withToken($this->hubJwt())->getJson('/api/hub/widgets/whoami')->assertOk();
    }

    public function test_level_two_api_token_is_the_single_user(): void
    {
        User::factory()->create(['email' => 'owner@example.test']);

        $this->withToken('ntd_api_level-two-token-1234567890')->getJson('/api/hub/widgets/whoami')
            ->assertOk()->assertJson(['user' => 'owner@example.test']);

        $this->withToken('wrong')->getJson('/api/hub/widgets/whoami')->assertUnauthorized();
        $this->getJson('/api/hub/widgets/whoami')->assertUnauthorized();
    }

    /** The message the verifier throws (and the middleware logs) for a token it refuses. */
    private function verifierError(string $jwt): string
    {
        try {
            app(HubTokenVerifier::class)->verify($jwt);
        } catch (UnexpectedValueException $e) {
            return $e->getMessage();
        }

        $this->fail('The token was accepted.');
    }

    public function test_a_token_the_jwt_library_cannot_even_read_is_a_401_not_a_500(): void
    {
        // php-jwt throws DomainException / InvalidArgumentException (not UnexpectedValueException) for some broken tokens and keys.
        foreach ([new \DomainException('Algorithm not supported'), new \InvalidArgumentException('Key may not be empty')] as $error) {
            $this->mock(\NothingToDo\HubClient\HubTokenVerifier::class)->shouldReceive('verify')->once()->andThrow($error);

            $this->withToken('aaa.bbb.ccc')->getJson('/api/hub/widgets/whoami')
                ->assertUnauthorized()->assertJsonPath('message', 'The access token from the hub is invalid.');
        }
    }
}
