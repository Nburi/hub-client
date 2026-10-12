<?php

namespace NothingToDo\HubClient\Tests;

use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use NothingToDo\HubClient\HubAccounts;

/** "Mit nothing-to-do anmelden" from the app's side (auth.md steps 2, 5 and 6). */
class SignInTest extends TestCase
{
    private array $sent = [];

    private function fakeHubTokenAndUserinfo(array $userinfo): void
    {
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode(['access_token' => 'at', 'token_type' => 'Bearer', 'expires_in' => 900, 'id_token' => 'x.y.z'])),
            new Response(200, [], json_encode($userinfo)),
        ]));
        $stack->push(Middleware::history($this->sent));

        Socialite::driver('nothing-to-do')->setHttpClient(new Client(['handler' => $stack]));
    }

    public function test_redirect_goes_to_the_hub_with_pkce(): void
    {
        $location = $this->get('/auth/hub/redirect')->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith(self::HUB.'/oauth/authorize?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('client-123', $query['client_id']);
        $this->assertSame('openid profile email', $query['scope']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('https://voci.example.test/auth/hub/callback', $query['redirect_uri']);
    }

    public function test_callback_signs_in_and_links_an_existing_account_by_verified_email(): void
    {
        $existing = User::factory()->create(['email' => 'Robin@Example.test']);
        $this->get('/auth/hub/redirect');
        $state = session('state');

        $this->fakeHubTokenAndUserinfo(['sub' => '42', 'name' => 'Robin', 'email' => 'robin@example.test', 'email_verified' => true]);

        $this->get("/auth/hub/callback?code=abc&state={$state}")->assertRedirect('/');

        $this->assertAuthenticatedAs($existing);
        $this->assertSame('42', $existing->fresh()->hub_sub);
        $this->assertSame(self::HUB.'/oauth/userinfo', (string) $this->sent[1]['request']->getUri());
        $this->assertSame('Bearer at', $this->sent[1]['request']->getHeaderLine('Authorization'));
    }

    public function test_cancelled_or_broken_sign_in_goes_back_to_login_with_a_message(): void
    {
        $this->get('/auth/hub/callback?error=access_denied')->assertRedirect('/login')->assertSessionHas('status');
        $this->get('/auth/hub/callback?code=abc&state=wrong')->assertRedirect('/login')->assertSessionHas('status');
        $this->assertGuest();
    }

    public function test_accounts_are_found_by_sub_first(): void
    {
        $linked = User::factory()->create(['hub_sub' => '42', 'email' => 'old@example.test']);

        $this->assertTrue(HubAccounts::resolve($this->hubUser('42', 'new@example.test', true))->is($linked));
    }

    public function test_unverified_email_never_takes_over_an_account(): void
    {
        $existing = User::factory()->create(['email' => 'robin@example.test']);

        $user = HubAccounts::resolve($this->hubUser('43', 'robin2@example.test', false));
        $this->assertFalse($user->is($existing));

        $this->assertNull($existing->fresh()->hub_sub);
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        HubAccounts::resolve($this->hubUser('44', 'robin@example.test', false)); // same email, unverified → would be a new account
    }

    public function test_new_hub_user_gets_a_new_account(): void
    {
        $user = HubAccounts::resolve($this->hubUser('45', 'neu@example.test', true, 'Neu Person'));

        $this->assertSame('Neu Person', $user->name);
        $this->assertSame('45', $user->hub_sub);
    }

    private function hubUser(string $sub, string $email, bool $verified, string $name = 'Robin'): SocialiteUser
    {
        return (new SocialiteUser)
            ->setRaw(['sub' => $sub, 'email' => $email, 'email_verified' => $verified, 'name' => $name])
            ->map(['id' => $sub, 'email' => $email, 'name' => $name]);
    }
}
