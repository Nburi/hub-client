<?php

namespace NothingToDo\HubClient\Tests;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use NothingToDo\HubClient\Events\HubUserLoggedOut;
use NothingToDo\HubClient\HubAccounts;
use NothingToDo\HubClient\Http\Middleware\EndLoggedOutSessions;

/**
 * "Überall abmelden" from the app's side: OpenID Connect Back-Channel Logout 1.0 (auth.md).
 * The hub POSTs a signed Logout Token; every session of that person ends, whatever the session driver.
 */
class BackChannelLogoutTest extends TestCase
{
    private const URL = '/auth/hub/backchannel-logout';

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeHubKeys();

        // Something behind the `web` group to see whether a session is still alive.
        Route::middleware('web')->get('/_probe', fn () => auth()->check() ? 'signed-in' : 'guest');
    }

    private function logout(array $claims = [], array $header = []): \Illuminate\Testing\TestResponse
    {
        return $this->post(self::URL, ['logout_token' => $this->logoutJwt($claims, $header)]);
    }

    // ---- the happy path ---------------------------------------------------------------------

    public function test_a_valid_token_ends_the_sessions_of_that_person(): void
    {
        $user = User::factory()->create(['hub_sub' => '42', 'remember_token' => 'old-remember-token']);

        $this->logout()->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $user->refresh();
        $this->assertNotNull($user->hub_logged_out_at);
        $this->assertNotSame('old-remember-token', $user->remember_token);
    }

    public function test_the_answer_is_the_same_for_a_person_without_an_account(): void
    {
        $known = User::factory()->create(['hub_sub' => '42']);

        $this->logout(['sub' => '999'])->assertOk()->assertSee('', false);
        $this->logout(['sub' => '42'])->assertOk()->assertSee('', false);

        $this->assertNotNull($known->refresh()->hub_logged_out_at);
    }

    public function test_it_is_idempotent_and_tells_the_app(): void
    {
        Event::fake([HubUserLoggedOut::class]);
        User::factory()->create(['hub_sub' => '42']);

        $this->logout()->assertOk();
        $this->logout()->assertOk();

        Event::assertDispatchedTimes(HubUserLoggedOut::class, 2);
        Event::assertDispatched(HubUserLoggedOut::class, fn ($e) => $e->sub === '42' && $e->user->hub_sub === '42');
    }

    public function test_a_session_that_started_before_the_logout_ends_on_its_next_request(): void
    {
        $user = User::factory()->create(['hub_sub' => '42']);
        $session = [EndLoggedOutSessions::SESSION_KEY => time() - 600];

        $this->actingAs($user)->withSession($session)->get('/_probe')->assertSee('signed-in');
        $this->logout()->assertOk();

        $this->actingAs($user->refresh())->withSession($session)->get('/_probe')->assertSee('guest');
        $this->assertGuest();
    }

    public function test_a_session_without_a_start_stamp_counts_as_old(): void
    {
        // Sessions from before the app updated the SDK have no stamp.
        $user = User::factory()->create(['hub_sub' => '42']);
        $this->logout()->assertOk();

        $this->actingAs($user->refresh())->get('/_probe')->assertSee('guest');
    }

    public function test_signing_in_again_afterwards_starts_a_session_that_stays(): void
    {
        $user = User::factory()->create(['hub_sub' => '42']);
        $this->logout()->assertOk();

        $this->actingAs($user->refresh())
            ->withSession([EndLoggedOutSessions::SESSION_KEY => time() + 5])
            ->get('/_probe')->assertSee('signed-in');
    }

    public function test_every_login_stamps_when_the_session_started(): void
    {
        $user = User::factory()->create(['hub_sub' => '42']);
        $state = $this->startHubLogin();
        $this->fakeHubLogin($this->hubUserinfo('42'));

        $this->get("/auth/hub/callback?code=abc&state={$state}")->assertRedirect('/');

        $this->assertEqualsWithDelta(time(), session(EndLoggedOutSessions::SESSION_KEY), 5);
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_guest_costs_nothing_and_is_left_alone(): void
    {
        $this->get('/_probe')->assertSee('guest');
    }

    public function test_database_sessions_of_the_person_are_deleted_at_once(): void
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->create(['hub_sub' => '42']);
        $other = User::factory()->create(['hub_sub' => '43']);
        foreach ([[$user, 'mine-1'], [$user, 'mine-2'], [$other, 'theirs']] as [$owner, $id]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $owner->id, 'payload' => '', 'last_activity' => time()]);
        }

        $this->logout()->assertOk();

        $this->assertSame(['theirs'], DB::table('sessions')->pluck('id')->all());
    }

    // ---- what is refused --------------------------------------------------------------------

    public function test_no_token_is_a_bad_request(): void
    {
        $this->post(self::URL)->assertStatus(400)->assertJson(['error' => 'invalid_request'])->assertHeader('Cache-Control', 'no-store, private');
        $this->post(self::URL, ['logout_token' => ['a']])->assertStatus(400);
    }

    public function test_only_post_is_allowed(): void
    {
        $this->get(self::URL)->assertStatus(405);
    }

    public function test_refuses_what_the_hub_did_not_send_or_did_not_mean_this_way(): void
    {
        $user = User::factory()->create(['hub_sub' => '42']);
        $nonce = ['nonce' => 'abc'];

        foreach ([
            'wrong issuer' => $this->logoutJwt(['iss' => 'https://evil.example.test']),
            'another client' => $this->logoutJwt(['aud' => 'someone-else']),
            'the app id is not the client id' => $this->logoutJwt(['aud' => 'voci']),
            'an access-token type' => $this->logoutJwt([], ['typ' => 'JWT']),
            'no events' => $this->logoutJwt(['events' => false]),
            'another event' => $this->logoutJwt(['events' => ['http://schemas.openid.net/event/other' => new \stdClass]]),
            'a nonce' => $this->logoutJwt($nonce),
            'no sub and no sid' => $this->logoutJwt(['sub' => false]),
            'no jti' => $this->logoutJwt(['jti' => false]),
            'no exp' => $this->logoutJwt(['exp' => false]),
            'expired' => $this->logoutJwt(['iat' => time() - 400, 'exp' => time() - 300]),
            'issued long ago' => $this->logoutJwt(['iat' => time() - 200, 'exp' => time() + 600]),
            'issued in the future' => $this->logoutJwt(['iat' => time() + 300, 'exp' => time() + 600]),
            'a widget token' => $this->hubJwt(),
            'unknown key' => $this->logoutJwt(kid: 'not-the-hub-key'),
            'garbage' => 'not.a.token',
        ] as $why => $token) {
            $this->post(self::URL, ['logout_token' => $token])->assertStatus(400, $why);
        }

        $this->assertNull($user->refresh()->hub_logged_out_at, 'nothing above may have ended a session');
    }

    public function test_a_token_for_a_browser_session_only_is_refused_because_sessions_end_per_person(): void
    {
        User::factory()->create(['hub_sub' => '42']);

        $this->logout(['sub' => false, 'sid' => 'abc'])->assertStatus(400);
    }

    public function test_a_tampered_token_is_refused(): void
    {
        $user = User::factory()->create(['hub_sub' => '42']);
        [$header, $payload, $signature] = explode('.', $this->logoutJwt());
        $forged = $header.'.'.rtrim(strtr(base64_encode(json_encode([
            'iss' => self::HUB, 'aud' => 'client-123', 'sub' => '42', 'iat' => time(), 'exp' => time() + 60,
            'jti' => 'x', 'events' => ['http://schemas.openid.net/event/backchannel-logout' => new \stdClass],
        ])), '+/', '-_'), '=').'.'.$signature;

        $this->post(self::URL, ['logout_token' => $forged])->assertStatus(400);
        $this->assertNull($user->refresh()->hub_logged_out_at);
    }

    public function test_the_same_token_works_once(): void
    {
        $user = User::factory()->create(['hub_sub' => '42']);
        $token = $this->logoutJwt();

        $this->post(self::URL, ['logout_token' => $token])->assertOk();
        $user->forceFill(['hub_logged_out_at' => null])->save();
        $this->post(self::URL, ['logout_token' => $token])->assertStatus(400);

        $this->assertNull($user->refresh()->hub_logged_out_at, 'a replay ends nothing');
    }

    public function test_the_hub_rotating_its_key_is_followed(): void
    {
        User::factory()->create(['hub_sub' => '42']);
        $this->logout()->assertOk();

        $this->fakeHubKeys('hub-key-2');

        $this->post(self::URL, ['logout_token' => $this->logoutJwt()])->assertOk();
    }

    public function test_a_server_error_is_reported_so_the_hub_tries_again(): void
    {
        User::factory()->create(['hub_sub' => '42']);
        config(['hub-client.logout.backchannel.column' => 'column_that_does_not_exist']);

        $this->logout()->assertStatus(500)->assertJson(['error' => 'server_error']);
    }

    public function test_a_late_delivery_does_not_end_a_session_the_person_started_after_signing_out(): void
    {
        // A retry arrives long after the person signed out at the hub – and they signed in again in between.
        $user = User::factory()->create(['hub_sub' => '42']);
        $signedOutAt = time() - 120;
        $newSession = [EndLoggedOutSessions::SESSION_KEY => time() - 30];
        $oldSession = [EndLoggedOutSessions::SESSION_KEY => time() - 600];

        $this->logout(['signed_out_at' => $signedOutAt, 'iat' => time()])->assertOk();

        $user->refresh();
        $this->assertSame($signedOutAt, HubAccounts::loggedOutAt($user)->getTimestamp(), 'the mark is the hub\'s moment, not the moment of the call');
        $this->actingAs($user)->withSession($newSession)->get('/_probe')->assertSee('signed-in');
        $this->actingAs($user)->withSession($oldSession)->get('/_probe')->assertSee('guest');
    }

    public function test_the_mark_only_moves_forward(): void
    {
        $user = User::factory()->create(['hub_sub' => '42']);

        $this->logout(['signed_out_at' => time() - 10])->assertOk();
        $mark = HubAccounts::loggedOutAt($user->refresh())->getTimestamp();
        $this->logout(['signed_out_at' => time() - 500])->assertOk();

        $this->assertSame($mark, HubAccounts::loggedOutAt($user->refresh())->getTimestamp());
    }

    public function test_a_signed_out_at_that_makes_no_sense_counts_as_now(): void
    {
        $user = User::factory()->create(['hub_sub' => '42']);

        foreach (['yesterday', -5, 0, time() + 5000, ['x']] as $bad) {
            $user->forceFill(['hub_logged_out_at' => null])->save();
            $this->logout(['signed_out_at' => $bad])->assertOk();

            $this->assertEqualsWithDelta(time(), HubAccounts::loggedOutAt($user->refresh())->getTimestamp(), 5, json_encode($bad));
        }
    }

    public function test_a_route_with_auth_signs_the_person_out_before_auth_looks_at_them(): void
    {
        // Laravel sorts `auth` ahead of group middleware that is not in its priority list: the person must not pass `auth` once more.
        Route::middleware(['web', 'auth'])->get('/_private', fn () => 'private page');
        $user = User::factory()->create(['hub_sub' => '42']);
        $session = [EndLoggedOutSessions::SESSION_KEY => time() - 600];

        $this->actingAs($user)->withSession($session)->get('/_private')->assertOk()->assertSee('private page');
        $this->logout()->assertOk();

        $this->actingAs($user->refresh())->withSession($session)->get('/_private')->assertRedirect(route('login'));
    }

    public function test_an_unknown_key_id_asks_the_hub_for_its_keys_once_in_a_while_and_keeps_the_old_keys(): void
    {
        $jwksRequests = fn () => Http::recorded()->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/oauth/jwks'))->count();
        User::factory()->create(['hub_sub' => '42']);

        $this->logout()->assertOk();                      // loads the keys: 1
        $this->assertSame(1, $jwksRequests());

        $this->post(self::URL, ['logout_token' => $this->logoutJwt(kid: 'unknown-1')])->assertStatus(400);   // refresh: 2
        $this->post(self::URL, ['logout_token' => $this->logoutJwt(kid: 'unknown-2')])->assertStatus(400);   // locked: no request
        $this->post(self::URL, ['logout_token' => $this->logoutJwt(kid: 'unknown-3')])->assertStatus(400);
        $this->assertSame(2, $jwksRequests(), 'a flood of made-up key ids costs the hub one request, not one each');

        // The hub is down when the next refresh would happen: the keys we have stay good.
        Cache::forget('hub-client:jwks-refresh:'.md5(self::HUB));
        $this->hubKeysDown = true;
        $this->post(self::URL, ['logout_token' => $this->logoutJwt(kid: 'unknown-4')])->assertStatus(400);
        $this->hubKeysDown = false;
        $this->logout()->assertOk();
    }

    // ---- wiring -----------------------------------------------------------------------------

    public function test_the_route_has_no_session_and_no_csrf_check(): void
    {
        $route = Route::getRoutes()->getByName('hub-client.backchannel_logout');

        $this->assertNotNull($route);
        $middleware = $route->gatherMiddleware();
        $this->assertNotContains('web', $middleware);
        $this->assertNotContains(\Illuminate\Session\Middleware\StartSession::class, $middleware);
        $this->assertNotContains(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, $middleware);
    }

    public function test_the_manifest_announces_where_to_call(): void
    {
        $this->getJson('/.well-known/nothing-to-do.json')
            ->assertJsonPath('auth.backchannel_logout_uri', 'https://voci.example.test/auth/hub/backchannel-logout');
    }

    public function test_an_app_that_declares_its_own_auth_block_keeps_it_and_gets_the_uri(): void
    {
        config(['hub-client.manifest.auth' => ['redirect_uris' => ['https://voci.example.test/auth/hub/callback']]]);

        $this->getJson('/.well-known/nothing-to-do.json')
            ->assertJsonPath('auth.redirect_uris.0', 'https://voci.example.test/auth/hub/callback')
            ->assertJsonPath('auth.backchannel_logout_uri', 'https://voci.example.test/auth/hub/backchannel-logout');
    }

    public function test_an_app_can_declare_another_uri(): void
    {
        config(['hub-client.manifest.auth' => [
            'redirect_uris' => ['https://voci.example.test/auth/hub/callback'],
            'backchannel_logout_uri' => 'https://voci.example.test/somewhere/else',
        ]]);

        $this->getJson('/.well-known/nothing-to-do.json')
            ->assertJsonPath('auth.backchannel_logout_uri', 'https://voci.example.test/somewhere/else');
    }

    public function test_the_alias_is_there_for_apps_that_add_the_middleware_themselves(): void
    {
        $this->assertSame(EndLoggedOutSessions::class, app('router')->getMiddleware()['hub.session']);
    }
}
