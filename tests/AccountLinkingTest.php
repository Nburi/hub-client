<?php

namespace NothingToDo\HubClient\Tests;

use App\Models\User;
use Laravel\Socialite\Two\User as SocialiteUser;
use NothingToDo\HubClient\Exceptions\AccountConflict;
use NothingToDo\HubClient\HubAccounts;

/**
 * How a hub account and a local account become one – and when they must not (docs/family.md).
 * The rule behind every test: an email address alone never joins two accounts.
 */
class AccountLinkingTest extends TestCase
{
    private function login(string $sub = '42', string $email = 'robin@example.test', bool $verified = true)
    {
        $state = $this->startHubLogin();
        $this->fakeHubLogin($this->hubUserinfo($sub, $email, $verified));

        return $this->get("/auth/hub/callback?code=abc&state={$state}");
    }

    private function hubUser(string $sub, string $email, bool $verified): SocialiteUser
    {
        return (new SocialiteUser)->setRaw(['sub' => $sub, 'email' => $email, 'email_verified' => $verified])->map(['id' => $sub, 'email' => $email, 'name' => 'Robin']);
    }

    // ---- signing in ---------------------------------------------------------------------------------

    public function test_a_stranger_who_registered_the_email_first_does_not_get_the_hub_account(): void
    {
        // The attack: registers victim@… locally (unverified, with a password they know), then the victim signs in through the hub.
        $squatter = User::factory()->unverified()->create(['email' => 'victim@example.test']);

        $this->login('42', 'victim@example.test', verified: true)
            ->assertRedirect('/login')
            ->assertSessionHas('hub_status.tone', 'error');

        $this->assertGuest();
        $this->assertNull($squatter->fresh()->hub_sub);
        $this->assertSame(1, User::where('email', 'victim@example.test')->count(), 'no second account, no merge');
    }

    public function test_by_default_even_a_verified_email_is_not_enough(): void
    {
        $existing = User::factory()->create(['email' => 'robin@example.test']); // verified

        $this->login()->assertRedirect('/login')->assertSessionHas('status');

        $this->assertGuest();
        $this->assertNull($existing->fresh()->hub_sub);
    }

    public function test_the_refusal_tells_the_person_what_to_do_instead(): void
    {
        config(['app.name' => 'Voci']);
        User::factory()->create(['email' => 'robin@example.test']);

        $this->login()->assertSessionHas('status', 'Zu dieser E-Mail-Adresse gibt es in Voci schon ein Konto. Melde dich damit an und verbinde den nothing-to-do hub danach in den Kontoeinstellungen.');
    }

    public function test_opt_in_links_when_both_addresses_are_verified(): void
    {
        config(['hub-client.accounts.link_by_email' => true]);
        $existing = User::factory()->create(['email' => 'Robin@Example.test']);

        $this->login('42', 'robin@example.test', verified: true)->assertRedirect('/');

        $this->assertAuthenticatedAs($existing);
        $this->assertSame('42', $existing->fresh()->hub_sub);
        $this->assertTrue(HubAccounts::hasLocalPassword($existing->fresh()), 'the local password keeps working');
    }

    public function test_opt_in_still_refuses_a_local_address_nobody_verified(): void
    {
        config(['hub-client.accounts.link_by_email' => true]);
        $squatter = User::factory()->unverified()->create(['email' => 'robin@example.test']);

        $this->login()->assertRedirect('/login');

        $this->assertGuest();
        $this->assertNull($squatter->fresh()->hub_sub);
    }

    public function test_opt_in_still_refuses_when_the_hub_does_not_vouch_for_the_address(): void
    {
        config(['hub-client.accounts.link_by_email' => true]);
        $existing = User::factory()->create(['email' => 'robin@example.test']);

        $this->login('42', 'robin@example.test', verified: false)->assertRedirect('/login');

        $this->assertNull($existing->fresh()->hub_sub);
    }

    public function test_opt_in_never_takes_over_an_account_that_belongs_to_another_hub_account(): void
    {
        config(['hub-client.accounts.link_by_email' => true]);
        $existing = User::factory()->create(['email' => 'robin@example.test', 'hub_sub' => '7']);

        $this->login('42', 'robin@example.test', verified: true)->assertRedirect('/login');

        $this->assertSame('7', $existing->fresh()->hub_sub);
    }

    public function test_sign_in_is_always_by_sub_even_when_the_hub_email_changed(): void
    {
        $user = User::factory()->create(['email' => 'old@example.test', 'hub_sub' => '42']);

        $this->login('42', 'brand-new@example.test')->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
    }

    // ---- connecting while signed in -----------------------------------------------------------------

    public function test_connect_is_only_for_signed_in_people(): void
    {
        $this->get('/auth/hub/connect')->assertRedirect(route('login'));
    }

    public function test_a_signed_in_person_connects_without_any_email_matching(): void
    {
        $user = User::factory()->create(['email' => 'local@example.test']);
        $this->actingAs($user);

        $state = $this->startHubLogin('/auth/hub/connect?return=/einstellungen');
        $this->fakeHubLogin($this->hubUserinfo('42', 'a-completely-different@example.test'));

        $this->get("/auth/hub/callback?code=abc&state={$state}")
            ->assertRedirect('/einstellungen')
            ->assertSessionHas('hub_status', ['tone' => 'ok', 'text' => 'Der nothing-to-do hub ist jetzt mit deinem Konto verbunden.']);

        $this->assertSame('42', $user->fresh()->hub_sub);
        $this->assertAuthenticatedAs($user);
        $this->assertNull(session('hub-client.sso'), 'a connect does not turn the session into a hub session');
    }

    public function test_connect_only_ever_returns_to_a_path_on_this_app(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        foreach (['//evil.example.test', 'https://evil.example.test/x', '/\\evil.example.test'] as $return) {
            $state = $this->startHubLogin('/auth/hub/connect?return='.urlencode($return));
            $this->fakeHubLogin($this->hubUserinfo((string) random_int(100, 999)));
            $this->get("/auth/hub/callback?code=abc&state={$state}")->assertRedirect('/');
            $user->forceFill(['hub_sub' => null])->save();
        }
    }

    public function test_a_hub_account_that_belongs_to_another_local_account_is_refused(): void
    {
        User::factory()->create(['hub_sub' => '42']);
        $me = User::factory()->create();
        $this->actingAs($me);

        $state = $this->startHubLogin('/auth/hub/connect');
        $this->fakeHubLogin($this->hubUserinfo('42'));

        $this->get("/auth/hub/callback?code=abc&state={$state}")->assertSessionHas('hub_status.tone', 'error');

        $this->assertNull($me->fresh()->hub_sub);
    }

    public function test_an_account_that_is_connected_to_another_hub_account_is_refused(): void
    {
        $me = User::factory()->create(['hub_sub' => '7']);
        $this->actingAs($me);

        $state = $this->startHubLogin('/auth/hub/connect');
        $this->fakeHubLogin($this->hubUserinfo('42'));

        $this->get("/auth/hub/callback?code=abc&state={$state}")->assertSessionHas('hub_status.tone', 'error');

        $this->assertSame('7', $me->fresh()->hub_sub);
    }

    public function test_connecting_the_same_hub_account_again_is_fine(): void
    {
        $me = User::factory()->create(['hub_sub' => '42']);
        $this->actingAs($me);

        $state = $this->startHubLogin('/auth/hub/connect');
        $this->fakeHubLogin($this->hubUserinfo('42'));

        $this->get("/auth/hub/callback?code=abc&state={$state}")->assertSessionHas('hub_status.tone', 'ok');
    }

    public function test_a_connect_whose_session_ended_in_between_never_signs_anyone_in(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $state = $this->startHubLogin('/auth/hub/connect');
        $this->fakeHubLogin($this->hubUserinfo('42', 'robin@example.test'));
        auth()->logout();

        $this->get("/auth/hub/callback?code=abc&state={$state}")->assertRedirect('/login')->assertSessionHas('hub_status.tone', 'error');

        $this->assertGuest();
        $this->assertNull($user->fresh()->hub_sub);
    }

    // ---- disconnecting ------------------------------------------------------------------------------

    public function test_disconnect_needs_a_signed_in_person(): void
    {
        $this->post('/auth/hub/disconnect')->assertRedirect(route('login'));
    }

    public function test_a_person_with_their_own_password_can_disconnect(): void
    {
        $user = User::factory()->create(['hub_sub' => '42']);

        $this->actingAs($user)->post('/auth/hub/disconnect', ['return' => '/einstellungen'])
            ->assertRedirect('/einstellungen')
            ->assertSessionHas('hub_status.tone', 'ok');

        $this->assertNull($user->fresh()->hub_sub);
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_hub_only_account_must_set_a_password_first(): void
    {
        $user = HubAccounts::signIn($this->hubUser('42', 'neu@example.test', true));

        $this->actingAs($user)->post('/auth/hub/disconnect')
            ->assertRedirect('/')
            ->assertSessionHas('hub_status', ['tone' => 'error', 'text' => 'Lege zuerst ein Passwort fest, sonst kannst du dich nach dem Trennen nicht mehr anmelden.']);

        $this->assertSame('42', $user->fresh()->hub_sub);

        // After the person chose a password, it works.
        HubAccounts::markPasswordSet($user->fresh());
        $this->actingAs($user->fresh())->post('/auth/hub/disconnect')->assertSessionHas('hub_status.tone', 'ok');
        $this->assertNull($user->fresh()->hub_sub);
    }

    public function test_an_account_without_any_password_cannot_disconnect(): void
    {
        // e.g. the calendar: hub-only accounts have password = null
        $user = User::factory()->create(['hub_sub' => '42']);
        \Illuminate\Support\Facades\DB::table('users')->where('id', $user->id)->update(['password' => '']);

        $this->actingAs($user->fresh())->post('/auth/hub/disconnect')->assertSessionHas('hub_status.tone', 'error');

        $this->assertSame('42', $user->fresh()->hub_sub);
    }

    public function test_an_app_can_decide_itself_who_has_a_password(): void
    {
        HubAccounts::hasPasswordUsing(fn () => false);
        $user = User::factory()->create(['hub_sub' => '42']);

        $this->actingAs($user)->post('/auth/hub/disconnect')->assertSessionHas('hub_status.tone', 'error');

        HubAccounts::hasPasswordUsing(null);
    }

    public function test_disconnecting_an_account_that_is_not_connected_says_so(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/auth/hub/disconnect')->assertSessionHas('hub_status', ['tone' => 'error', 'text' => 'Dein Konto ist gar nicht mit dem nothing-to-do hub verbunden.']);
    }

    public function test_conflicts_carry_a_reason_for_apps_that_want_to_react(): void
    {
        $user = User::factory()->create();

        try {
            HubAccounts::disconnect($user);
            $this->fail('expected a conflict');
        } catch (AccountConflict $e) {
            $this->assertSame(AccountConflict::NOT_CONNECTED, $e->reason);
        }
    }

    public function test_an_account_made_by_the_apps_own_creator_still_counts_as_password_never_chosen(): void
    {
        // The app creates hub accounts its own way and stores a random password (not null): the marker must still be set.
        HubAccounts::createUsing(fn (SocialiteUser $hubUser) => User::factory()->make(['email' => $hubUser->getEmail(), 'password' => bcrypt('random-nobody-knows')]));

        try {
            $this->login('77', 'new@example.test')->assertRedirect('/');

            $user = User::where('email', 'new@example.test')->firstOrFail();
            $this->assertTrue((bool) $user->hub_password_unset);
            $this->assertFalse(HubAccounts::hasLocalPassword($user), 'a hub-only person must set a password before disconnecting');
            $this->actingAs($user)->post('/auth/hub/disconnect')->assertSessionHas('hub_status.tone', 'error');
        } finally {
            HubAccounts::createUsing(null);
        }
    }

    public function test_a_cancelled_connect_says_connecting_was_cancelled_not_signing_in(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->startHubLogin('/auth/hub/connect?return=/einstellungen');

        $this->get('/auth/hub/callback?error=access_denied')
            ->assertRedirect('/einstellungen')
            ->assertSessionHas('hub_status', ['tone' => 'error', 'text' => 'Das Verbinden mit dem nothing-to-do hub wurde abgebrochen. An deinem Konto hat sich nichts geändert.']);
        $this->assertNull($user->fresh()->hub_sub);
    }

    public function test_a_cancelled_sign_in_keeps_its_own_words(): void
    {
        $this->startHubLogin();

        $this->get('/auth/hub/callback?error=access_denied')
            ->assertRedirect('/login')
            ->assertSessionHas('hub_status', ['tone' => 'error', 'text' => 'Die Anmeldung über den nothing-to-do hub wurde abgebrochen.']);
    }

    public function test_connecting_and_signing_in_forget_a_stale_empty_app_list(): void
    {
        // The hub did not know this person a moment ago (an empty list is cached): after connecting, the switcher must not wait for it to expire.
        $key = 'hub-client:family:'.md5(\NothingToDo\HubClient\Facades\Hub::url().'|42');
        \Illuminate\Support\Facades\Cache::put($key, [], 300);

        $user = User::factory()->create();
        $this->actingAs($user);
        $state = $this->startHubLogin('/auth/hub/connect');
        $this->fakeHubLogin($this->hubUserinfo('42', 'x@example.test'));
        $this->get("/auth/hub/callback?code=abc&state={$state}")->assertRedirect();

        $this->assertFalse(\Illuminate\Support\Facades\Cache::has($key));
    }
}
