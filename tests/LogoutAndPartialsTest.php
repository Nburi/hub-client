<?php

namespace NothingToDo\HubClient\Tests;

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use NothingToDo\HubClient\Facades\Hub;
use NothingToDo\HubClient\HubAccounts;
use PHPUnit\Framework\Attributes\DataProvider;

/** Hub::logoutUrl() and the sign-in / account partials: nothing visible when the hub isn't configured. */
class LogoutAndPartialsTest extends TestCase
{
    private const DISCOVERY = self::HUB.'/.well-known/openid-configuration';

    private function viaHub(string $idToken = 'the.id.token'): void
    {
        session(['hub-client.sso' => true, 'hub-client.id_token' => $idToken]);
    }

    // ---- logout -------------------------------------------------------------------------------------

    public function test_the_logout_url_points_at_the_hubs_end_session_endpoint_with_everything_it_needs(): void
    {
        Http::fake([self::DISCOVERY => Http::response(['end_session_endpoint' => self::HUB.'/oauth/logout'])]);
        $this->viaHub();

        $url = Hub::logoutUrl();

        $this->assertStringStartsWith(self::HUB.'/oauth/logout?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('client-123', $query['client_id']);
        $this->assertSame('the.id.token', $query['id_token_hint']);
        $this->assertSame('https://voci.example.test/', $query['post_logout_redirect_uri'], 'the start page, which the default manifest declares');
    }

    public function test_the_return_address_can_be_chosen(): void
    {
        Http::fake([self::DISCOVERY => Http::response(['end_session_endpoint' => self::HUB.'/oauth/logout'])]);
        $this->viaHub();

        parse_str(parse_url(Hub::logoutUrl('https://voci.example.test/abgemeldet'), PHP_URL_QUERY), $query);
        $this->assertSame('https://voci.example.test/abgemeldet', $query['post_logout_redirect_uri']);

        config(['hub-client.logout.post_logout_redirect' => 'https://voci.example.test/bye']);
        parse_str(parse_url(Hub::logoutUrl(), PHP_URL_QUERY), $query);
        $this->assertSame('https://voci.example.test/bye', $query['post_logout_redirect_uri']);
    }

    public function test_a_session_that_did_not_come_from_the_hub_never_goes_through_the_hub(): void
    {
        Http::fake();

        $this->assertNull(Hub::logoutUrl());
        $this->assertFalse(Hub::signedInViaHub());
        Http::assertNothingSent();
    }

    public function test_no_logout_url_without_a_hub_or_an_oidc_client(): void
    {
        Http::fake();
        $this->viaHub();

        config(['hub-client.client_id' => null]);
        $this->assertNull(Hub::logoutUrl());

        config(['hub-client.client_id' => 'client-123', 'hub-client.url' => null]);
        $this->assertNull(Hub::logoutUrl());
    }

    public function test_a_hub_that_cannot_be_asked_or_has_no_end_session_endpoint_means_no_hub_logout(): void
    {
        $this->viaHub();

        Http::fake([self::DISCOVERY => fn () => throw new ConnectionException('down')]);
        $this->assertNull(Hub::logoutUrl());

        \Illuminate\Support\Facades\Cache::flush();
        Http::fake([self::DISCOVERY => Http::response(['issuer' => self::HUB])]);
        $this->assertNull(Hub::logoutUrl(), 'an older hub');

        \Illuminate\Support\Facades\Cache::flush();
        Http::fake([self::DISCOVERY => Http::response(['end_session_endpoint' => 'javascript:alert(1)'])]);
        $this->assertNull(Hub::logoutUrl());
    }

    public function test_the_discovery_document_is_fetched_once_not_at_every_logout(): void
    {
        Http::fake([self::DISCOVERY => Http::response(['end_session_endpoint' => self::HUB.'/oauth/logout'])]);
        $this->viaHub();

        Hub::logoutUrl();
        Hub::logoutUrl();

        $this->assertSame(1, Http::recorded(fn (Request $r) => $r->url() === self::DISCOVERY)->count());
    }

    // ---- sign-in partial ----------------------------------------------------------------------------

    public function test_the_sign_in_link_is_shown_when_the_hub_is_configured(): void
    {
        $this->assertTrue(Hub::signInAvailable());

        $html = view('hub-client::sign-in')->render();

        $this->assertStringContainsString('class="hub-sign-in" href="'.route('hub-client.redirect').'">Mit nothing-to-do hub anmelden</a>', $html);
    }

    public static function unconfigured(): array
    {
        return [
            'no hub url' => [['hub-client.url' => null]],
            'no oidc client' => [['hub-client.client_id' => null]],
            'no app id' => [['hub-client.app_id' => null]],
            'routes switched off' => [['hub-client.auth_routes.enabled' => false]],
        ];
    }

    #[DataProvider('unconfigured')]
    public function test_without_a_hub_nobody_sees_a_button_or_a_word_about_it(array $config): void
    {
        config($config);

        // "enabled" is read when the routes are registered; the check itself looks at the config too.
        $this->assertFalse(Hub::signInAvailable());
        $this->assertSame('', trim(view('hub-client::sign-in')->render()));
        $this->assertSame('', trim(view('hub-client::account', ['user' => User::factory()->create()])->render()));
    }

    // ---- account partial ----------------------------------------------------------------------------

    public function test_the_account_partial_offers_to_connect_with_a_way_back(): void
    {
        $html = view('hub-client::account', ['user' => User::factory()->create(), 'return' => '/einstellungen'])->render();

        $this->assertStringContainsString('Nicht mit dem nothing-to-do hub verbunden.', $html);
        $this->assertStringContainsString(route('hub-client.connect', ['return' => '/einstellungen']), str_replace('&amp;', '&', $html));
        $this->assertStringNotContainsString('<form', $html);
    }

    public function test_the_account_partial_offers_to_disconnect_with_a_password(): void
    {
        $html = view('hub-client::account', ['user' => User::factory()->create(['hub_sub' => '42']), 'return' => '/einstellungen'])->render();

        $this->assertStringContainsString('Verbunden mit dem nothing-to-do hub.', $html);
        $this->assertStringContainsString('action="'.route('hub-client.disconnect').'"', $html);
        $this->assertStringContainsString('name="_token"', $html);
        $this->assertStringContainsString('name="return" value="/einstellungen"', $html);
        $this->assertStringContainsString('Von nothing-to-do hub trennen', $html);
    }

    public function test_the_account_partial_asks_for_a_password_first_when_there_is_none(): void
    {
        $user = HubAccounts::signIn((new \Laravel\Socialite\Two\User)->setRaw(['sub' => '5', 'email' => 'neu@example.test', 'email_verified' => true])->map(['id' => '5', 'email' => 'neu@example.test', 'name' => 'Neu']));

        $html = view('hub-client::account', ['user' => $user, 'setPasswordUrl' => '/passwort-festlegen'])->render();

        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringContainsString('Lege zuerst ein Passwort fest', $html);
        $this->assertStringContainsString('href="/passwort-festlegen">Passwort festlegen</a>', $html);
    }

    public function test_swiss_german_apps_get_the_german_words(): void
    {
        // Laravel does not fall back from de_CH to de: the package ships the locale itself.
        app()->setLocale('de_CH');

        $this->assertSame('Mit nothing-to-do hub anmelden', __('hub-client::messages.sign_in'));
        $this->assertSame('Passwort festlegen', __('hub-client::messages.set_password'));
    }

    public function test_the_account_partial_says_that_disconnecting_works_at_once_and_can_be_undone(): void
    {
        $user = User::factory()->create(['hub_sub' => '42']);

        $html = view('hub-client::account', ['user' => $user, 'return' => '/einstellungen'])->render();

        $this->assertStringContainsString('Von nothing-to-do hub trennen', $html);
        $this->assertStringContainsString('Das wirkt sofort. Verbinden kannst du ihn jederzeit mit einem Klick wieder.', $html);
    }

    public function test_the_account_partial_after_disconnecting_does_not_sound_like_something_is_missing(): void
    {
        $user = User::factory()->create();

        $html = view('hub-client::account', ['user' => $user, 'return' => '/einstellungen'])->render();

        $this->assertStringContainsString('Nicht mit dem nothing-to-do hub verbunden.', $html);
        $this->assertStringNotContainsString('Noch nicht', $html);
    }
}
