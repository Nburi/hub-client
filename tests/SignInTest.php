<?php

namespace NothingToDo\HubClient\Tests;

use App\Models\User;
use Laravel\Socialite\Two\User as SocialiteUser;
use NothingToDo\HubClient\Exceptions\AccountConflict;
use NothingToDo\HubClient\HubAccounts;

/** "Mit nothing-to-do hub anmelden" from the app's side (auth.md steps 2, 5 and 6). */
class SignInTest extends TestCase
{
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

    public function test_redirect_remembers_the_page_the_hub_link_was_for(): void
    {
        $user = User::factory()->create(['hub_sub' => '42']);

        $state = $this->startHubLogin('/auth/hub/redirect?return='.rawurlencode('/board?due=1'));
        $this->assertSame('/board?due=1', session('url.intended'));

        $this->fakeHubLogin($this->hubUserinfo('42'));
        $this->get("/auth/hub/callback?code=abc&state={$state}")->assertRedirect('/board?due=1');
        $this->assertAuthenticatedAs($user);
    }

    public function test_redirect_ignores_a_return_that_is_not_a_path_on_this_app(): void
    {
        foreach (['https://evil.example.test/', '//evil.example.test/x', '/\\evil', 'javascript:alert(1)', '', ['/x']] as $bad) {
            $this->startHubLogin('/auth/hub/redirect?'.http_build_query(['return' => $bad]));

            $this->assertNull(session('url.intended'), json_encode($bad));
            session()->flush();
        }
    }

    public function test_callback_signs_in_a_known_hub_account_and_remembers_how(): void
    {
        $user = User::factory()->create(['hub_sub' => '42', 'email' => 'old@example.test']);
        $state = $this->startHubLogin();
        $this->fakeHubLogin($this->hubUserinfo('42', 'new@example.test'), 'the.id.token');

        $this->get("/auth/hub/callback?code=abc&state={$state}")->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertTrue(session('hub-client.sso'));
        $this->assertSame('the.id.token', session('hub-client.id_token'));
    }

    public function test_the_userinfo_call_carries_the_access_token(): void
    {
        $sent = [];
        $stack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, [], json_encode(['access_token' => 'at', 'token_type' => 'Bearer', 'id_token' => 'x.y.z'])),
            new \GuzzleHttp\Psr7\Response(200, [], json_encode($this->hubUserinfo())),
        ]));
        $stack->push(\GuzzleHttp\Middleware::history($sent));
        \Laravel\Socialite\Facades\Socialite::driver('nothing-to-do')->setHttpClient(new \GuzzleHttp\Client(['handler' => $stack]));
        $state = $this->startHubLogin();

        $this->get("/auth/hub/callback?code=abc&state={$state}");

        $this->assertSame(self::HUB.'/oauth/userinfo', (string) $sent[1]['request']->getUri());
        $this->assertSame('Bearer at', $sent[1]['request']->getHeaderLine('Authorization'));
    }

    public function test_a_login_that_is_not_started_by_the_app_still_works_as_sign_in(): void
    {
        // Intent missing from the session (opened in another tab): it is a plain sign-in, never a connect.
        $this->get('/auth/hub/redirect');
        $state = session('state');
        $this->fakeHubLogin($this->hubUserinfo('77', 'neu@example.test'));
        session()->forget('hub-client.intent');

        $this->get("/auth/hub/callback?code=abc&state={$state}")->assertRedirect('/');

        $this->assertSame('77', User::where('email', 'neu@example.test')->value('hub_sub'));
    }

    public function test_cancelled_or_broken_sign_in_goes_back_to_login_with_a_message(): void
    {
        $this->get('/auth/hub/callback?error=access_denied')->assertRedirect('/login')->assertSessionHas('status', 'Die Anmeldung über den nothing-to-do hub wurde abgebrochen.');
        $this->get('/auth/hub/callback?code=abc&state=wrong')->assertRedirect('/login')->assertSessionHas('status');
        $this->assertGuest();
    }

    public function test_accounts_are_found_by_sub_first(): void
    {
        $linked = User::factory()->create(['hub_sub' => '42', 'email' => 'old@example.test']);

        $this->assertTrue(HubAccounts::signIn($this->hubUser('42', 'new@example.test', true))->is($linked));
    }

    public function test_resolve_is_still_there_for_apps_written_for_0_1(): void
    {
        $linked = User::factory()->create(['hub_sub' => '42']);

        $this->assertTrue(HubAccounts::resolve($this->hubUser('42', 'x@example.test', true))->is($linked));
    }

    public function test_new_hub_user_gets_a_new_account_that_knows_nobody_chose_its_password(): void
    {
        $user = HubAccounts::signIn($this->hubUser('45', 'neu@example.test', true, 'Neu Person'));

        $this->assertSame('Neu Person', $user->name);
        $this->assertSame('45', $user->hub_sub);
        $this->assertNotNull($user->email_verified_at, 'the hub vouches for the address');
        $this->assertTrue((bool) $user->hub_password_unset);
        $this->assertNotEmpty($user->getAuthPassword());
        $this->assertFalse(HubAccounts::hasLocalPassword($user));
    }

    public function test_an_unverified_hub_address_does_not_verify_the_new_account(): void
    {
        $user = HubAccounts::signIn($this->hubUser('46', 'unbestaetigt@example.test', false));

        $this->assertNull($user->email_verified_at);
    }

    public function test_an_app_can_create_accounts_its_own_way(): void
    {
        HubAccounts::createUsing(fn ($hubUser) => new User(['name' => 'Eigenbau', 'email' => $hubUser->getEmail(), 'password' => 'secret-pw-123']));

        $user = HubAccounts::signIn($this->hubUser('47', 'eigen@example.test', true));

        $this->assertSame('Eigenbau', $user->name);
        $this->assertSame('47', $user->hub_sub);

        HubAccounts::createUsing(null);
    }

    public function test_an_app_without_open_hub_registration_refuses_new_people(): void
    {
        config(['hub-client.accounts.create' => false]);

        try {
            HubAccounts::signIn($this->hubUser('48', 'fremd@example.test', true));
            $this->fail('expected a conflict');
        } catch (AccountConflict $e) {
            $this->assertSame(AccountConflict::NO_ACCOUNT, $e->reason);
        }

        $this->assertSame(0, User::where('email', 'fremd@example.test')->count());
    }

    private function hubUser(string $sub, string $email, bool $verified, string $name = 'Robin'): SocialiteUser
    {
        return (new SocialiteUser)
            ->setRaw(['sub' => $sub, 'email' => $email, 'email_verified' => $verified, 'name' => $name])
            ->map(['id' => $sub, 'email' => $email, 'name' => $name]);
    }
}
