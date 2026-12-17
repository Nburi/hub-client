<?php

namespace NothingToDo\HubClient\Tests;

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use NothingToDo\HubClient\Facades\Hub;

/** The app switcher: Hub::familyApps() and its Blade partial (docs/protocol/launcher.md). Never an error page. */
class FamilyAppsTest extends TestCase
{
    private const LAUNCHER = self::HUB.'/api/v1/launcher*';

    private function answer(?array $apps = null): array
    {
        return ['dashboard_url' => self::HUB.'/dashboard', 'connections_url' => self::HUB.'/connections', 'apps' => $apps ?? [
            ['id' => 'voci', 'name' => 'Voci', 'short_name' => null, 'start_url' => 'https://voci.example.test/', 'icon_url' => self::HUB.'/app-icons/voci?v=abc&signature=s', 'accent' => '#0B6F79', 'accent_dark' => '#5FB8C1', 'current' => true],
            ['id' => 'agenda', 'name' => 'Agenda', 'short_name' => 'Ag', 'start_url' => 'https://agenda.example.test/', 'icon_url' => null, 'accent' => '#2346B0', 'accent_dark' => '#8FA6EB', 'current' => false],
        ]];
    }

    private function person(array $state = ['hub_sub' => '42']): User
    {
        return User::factory()->create($state);
    }

    private function launcherCalls(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/api/v1/launcher'))->count();
    }

    public function test_it_lists_the_apps_of_a_connected_person(): void
    {
        Http::fake([self::LAUNCHER => Http::response($this->answer())]);

        $apps = Hub::familyApps($this->person());

        $this->assertSame(['voci', 'agenda'], array_column($apps, 'id'));
        $this->assertTrue($apps[0]['current']);
        $this->assertSame('#2346B0', $apps[1]['accent']);
        $this->assertSame(self::HUB.'/dashboard', Hub::dashboardUrl());
    }

    public function test_it_asks_with_the_app_token_for_this_person(): void
    {
        Http::fake([self::LAUNCHER => Http::response($this->answer())]);

        Hub::familyApps($this->person(['hub_sub' => '99']));

        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer ntd_app_events-token')
            && str_contains($r->url(), '/api/v1/launcher?hubuser=99'));
    }

    public function test_a_level_three_app_without_app_token_uses_client_credentials(): void
    {
        config(['hub-client.app_token' => null]);
        Http::fake([
            self::HUB.'/oauth/token' => Http::response(['access_token' => 'cc-token']),
            self::LAUNCHER => Http::response($this->answer()),
        ]);

        $this->assertCount(2, Hub::familyApps($this->person()));

        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer cc-token'));
    }

    public function test_the_user_defaults_to_the_signed_in_one(): void
    {
        Http::fake([self::LAUNCHER => Http::response($this->answer())]);

        $this->assertSame([], Hub::familyApps(), 'nobody signed in');

        $this->actingAs($this->person());
        $this->assertCount(2, Hub::familyApps());
    }

    public function test_it_is_cached_per_person(): void
    {
        Http::fake([self::LAUNCHER => Http::response($this->answer())]);
        $robin = $this->person(['hub_sub' => '42']);
        $alex = $this->person(['hub_sub' => '43']);

        Hub::familyApps($robin);
        Hub::familyApps($robin);
        $this->assertSame(1, $this->launcherCalls());

        Hub::familyApps($alex);
        $this->assertSame(2, $this->launcherCalls());
    }

    public function test_nothing_is_asked_without_a_hub_or_for_people_who_are_not_connected(): void
    {
        Http::fake();

        $this->assertSame([], Hub::familyApps($this->person(['hub_sub' => null])), 'not connected to the hub');

        config(['hub-client.url' => null]);
        $this->assertSame([], Hub::familyApps($this->person()), 'no hub configured');

        Http::assertNothingSent();
    }

    public function test_a_down_hub_shows_the_last_known_list_and_is_left_alone_for_a_while(): void
    {
        $robin = $this->person();
        Http::fake([self::LAUNCHER => Http::response($this->answer())]);
        Hub::familyApps($robin);

        Cache::forget('hub-client:family:'.md5(self::HUB.'|42')); // the fresh copy expired, the stale one stays
        Http::fake([self::LAUNCHER => fn () => throw new ConnectionException('Connection refused')]);
        $this->assertCount(2, Hub::familyApps($robin), 'last known list');
        $calls = $this->launcherCalls();

        $this->assertCount(2, Hub::familyApps($robin));
        $this->assertSame($calls, $this->launcherCalls(), 'no second try while the hub is known to be down');
    }

    public function test_a_down_hub_without_history_just_hides_the_switcher(): void
    {
        Http::fake([self::LAUNCHER => fn () => throw new ConnectionException('timed out')]);

        $this->assertSame([], Hub::familyApps($this->person()));
    }

    public function test_server_errors_and_rejected_tokens_hide_the_switcher_without_a_trace(): void
    {
        foreach ([500, 503, 401, 429] as $status) {
            Cache::flush();
            Http::fake([self::LAUNCHER => Http::response(['message' => 'no'], $status)]);

            $this->assertSame([], Hub::familyApps($this->person(['hub_sub' => (string) $status])), (string) $status);
        }
    }

    public function test_a_person_the_hub_does_not_know_for_this_app_gets_nothing_and_is_not_asked_again_soon(): void
    {
        Http::fake([self::LAUNCHER => Http::response(['message' => 'This app may not act for hub user'], 403)]);
        $robin = $this->person();

        $this->assertSame([], Hub::familyApps($robin));
        $this->assertSame([], Hub::familyApps($robin));

        $this->assertSame(1, $this->launcherCalls());
    }

    public function test_garbage_from_the_hub_is_dropped_not_shown(): void
    {
        Http::fake([self::LAUNCHER => Http::response(['apps' => [
            ['id' => 'ok', 'name' => 'Fine', 'start_url' => 'https://fine.example.test/', 'icon_url' => 'https://evil.example.test/track.png', 'accent' => 'red; background:url(x)', 'accent_dark' => '#123456', 'current' => 'yes'],
            ['id' => 'js', 'name' => 'Script', 'start_url' => 'javascript:alert(1)'],
            ['id' => 'noname', 'start_url' => 'https://x.example.test/'],
            'not an array',
            ['id' => 'long', 'name' => str_repeat('N', 100), 'start_url' => 'https://long.example.test/', 'icon_url' => 'javascript:alert(1)'],
        ]])]);

        $apps = Hub::familyApps($this->person());

        $this->assertSame(['ok', 'long'], array_column($apps, 'id'));
        $this->assertNull($apps[0]['icon_url'], 'only icons the hub serves itself');
        $this->assertNull($apps[0]['accent'], 'only #RRGGBB');
        $this->assertFalse($apps[0]['current'], 'only a real true');
        $this->assertSame(40, mb_strlen($apps[1]['name']));
        $this->assertNull($apps[1]['icon_url']);
    }

    public function test_disconnecting_forgets_the_cached_list(): void
    {
        Http::fake([self::LAUNCHER => Http::response($this->answer())]);
        $robin = $this->person();
        Hub::familyApps($robin);

        \NothingToDo\HubClient\HubAccounts::disconnect($robin);

        $this->assertSame([], Hub::familyApps($robin->fresh()), 'no hub account any more, nothing asked');
        Cache::forget('x');
        $this->assertNull(Cache::get('hub-client:family:'.md5(self::HUB.'|42')));
    }

    // ---- the partial --------------------------------------------------------------------------------

    public function test_the_partial_renders_dashboard_apps_and_the_current_one(): void
    {
        Http::fake([self::LAUNCHER => Http::response($this->answer())]);

        $html = view('hub-client::family-apps', ['user' => $this->person()])->render();

        $this->assertStringContainsString('<nav class="hub-family" aria-label="Deine Apps">', $html);
        $this->assertStringContainsString('href="'.self::HUB.'/dashboard">Zum nothing-to-do hub</a>', $html);
        $this->assertStringContainsString('hub-family__item is-current', $html);
        $this->assertStringContainsString('aria-current="page"', $html);
        $this->assertStringContainsString('--hub-accent: #0B6F79; --hub-accent-dark: #5FB8C1', $html);
        $this->assertStringContainsString('<img src="'.self::HUB.'/app-icons/voci?v=abc&amp;signature=s"', $html);
        $this->assertStringContainsString('<span class="hub-family__initial" aria-hidden="true">A</span>', $html, 'initial instead of a missing icon');
        $this->assertStringContainsString('<span>Ag</span>', $html, 'short name wins');
    }

    public function test_the_partial_renders_nothing_without_apps(): void
    {
        Http::fake([self::LAUNCHER => fn () => throw new ConnectionException('down')]);

        $this->assertSame('', trim(view('hub-client::family-apps', ['user' => $this->person()])->render()));
        $this->assertSame('', trim(view('hub-client::family-apps')->render()), 'nobody signed in');
    }

    public function test_the_partial_escapes_what_the_hub_sends(): void
    {
        Http::fake([self::LAUNCHER => Http::response(['apps' => [
            ['id' => 'x', 'name' => '<script>alert(1)</script>', 'start_url' => 'https://x.example.test/?a=1&b="2"', 'accent' => '#0B6F79'],
        ]])]);

        $html = view('hub-client::family-apps', ['user' => $this->person()])->render();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('&quot;2&quot;', $html);
    }

    public function test_a_hub_that_stops_knowing_a_person_replaces_the_last_known_list(): void
    {
        $robin = $this->person();
        Http::fake([self::LAUNCHER => Http::sequence()->push($this->answer())->push(['message' => 'not yours'], 403)->push(null, 500)]);

        $this->assertCount(2, Hub::familyApps($robin));

        $this->travel(2)->minutes(); // the good answer is no longer fresh (60 seconds)
        $this->assertSame([], Hub::familyApps($robin), 'the hub no longer knows this person: nothing to show');

        $this->travel(1)->minutes(); // the "I don't know you" answer is only kept for a few seconds
        $this->assertSame([], Hub::familyApps($robin), 'a hub that is down now must not bring the old list back');
    }

    public function test_the_unknown_person_answer_is_short_lived_so_a_new_connection_shows_up_soon(): void
    {
        $robin = $this->person();
        Http::fake([self::LAUNCHER => Http::sequence()->push(['message' => 'not yours'], 403)->push($this->answer())]);

        $this->assertSame([], Hub::familyApps($robin));

        $this->travel(30)->seconds();
        $this->assertCount(2, Hub::familyApps($robin));
    }
}
