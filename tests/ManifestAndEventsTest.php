<?php

namespace NothingToDo\HubClient\Tests;

use App\Models\User;
use App\Protocol\Schemas;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use NothingToDo\HubClient\Facades\Hub;
use NothingToDo\HubClient\Jobs\SendEvents;

class ManifestAndEventsTest extends TestCase
{
    public function test_manifest_route_serves_a_valid_manifest(): void
    {
        $manifest = $this->getJson('/.well-known/nothing-to-do.json')
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->json();

        $this->assertSame('https://voci.example.test/', $manifest['app']['start_url']);
        $this->assertSame(['https://voci.example.test/auth/hub/callback'], $manifest['auth']['redirect_uris']);
        $this->assertSame([], app(Schemas::class)->problems('manifest', json_decode(json_encode($manifest))));
    }

    public function test_emit_queues_a_valid_cloud_event(): void
    {
        Queue::fake();
        $user = User::factory()->create(['hub_sub' => '42']);

        $event = Hub::emit('goal', 17, ['title' => 'Unit 5', 'start' => '2026-10-14', 'all_day' => true], 1759429864000, $user);

        $this->assertSame('goal.upserted', $event['type']);
        $this->assertSame('goal/17', $event['subject']);
        $this->assertSame('42', $event['hubuser']);
        $this->assertSame('https://voci.example.test', $event['source']);
        $this->assertSame([], app(Schemas::class)->problems('event', json_decode(json_encode($event))));
        Queue::assertPushed(SendEvents::class, fn ($job) => $job->events === [$event]);

        $deleted = Hub::deleted('goal', 17, 1759429865000, $user);
        $this->assertSame('goal.deleted', $deleted['type']);
        $this->assertArrayNotHasKey('data', $deleted);
        $this->assertSame([], app(Schemas::class)->problems('event', json_decode(json_encode($deleted))));
    }

    public function test_level_three_skips_users_without_a_hub_account(): void
    {
        Queue::fake();
        $local = User::factory()->create(['hub_sub' => null]);

        $this->assertFalse(Hub::reportsFor($local));
        $this->assertNull(Hub::emit('goal', 1, ['title' => 'x', 'start' => '2026-10-14'], 1, $local));
        Queue::assertNothingPushed();
    }

    public function test_level_two_reports_without_hub_account(): void
    {
        Queue::fake();
        config(['hub-client.client_id' => null]);
        $user = User::factory()->create(['hub_sub' => null]);

        $this->assertTrue(Hub::reportsFor($user));
        $event = Hub::emit('goal', 1, ['title' => 'x', 'start' => '2026-10-14'], 1, $user);

        $this->assertArrayNotHasKey('hubuser', $event); // the hub uses the owner
        Queue::assertPushed(SendEvents::class);
    }

    public function test_without_hub_configuration_nothing_happens(): void
    {
        Queue::fake();
        config(['hub-client.url' => null]);

        $this->assertNull(Hub::emit('goal', 1, ['title' => 'x', 'start' => '2026-10-14']));
        Queue::assertNothingPushed();
    }

    public function test_job_posts_the_batch_with_the_app_token(): void
    {
        Http::fake([self::HUB.'/api/v1/events' => Http::response(null, 202)]);
        $event = Hub::event('goal.upserted', 'goal', 1, 1, null, ['title' => 'x', 'start' => '2026-10-14']);

        (new SendEvents([$event]))->withFakeQueueInteractions()->handle();

        Http::assertSent(fn ($request) => $request->url() === self::HUB.'/api/v1/events'
            && $request->hasHeader('Authorization', 'Bearer ntd_app_events-token')
            && $request->hasHeader('Content-Type', 'application/cloudevents-batch+json')
            && json_decode($request->body(), true) === [$event]);
    }

    public function test_hub_down_releases_the_job_for_later(): void
    {
        Http::fake([self::HUB.'/*' => Http::response(null, 503)]);
        $job = (new SendEvents([Hub::event('goal.deleted', 'goal', 1, 1, null)]))->withFakeQueueInteractions();

        $job->handle();

        $job->assertReleased(60);
    }

    public function test_connection_errors_release_too(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 7'));
        $job = (new SendEvents([Hub::event('goal.deleted', 'goal', 1, 1, null)]))->withFakeQueueInteractions();

        $job->handle();

        $job->assertReleased();
    }

    public function test_refused_events_are_logged_not_retried(): void
    {
        Http::fake([self::HUB.'/*' => Http::response(['message' => 'hubuser not allowed'], 403)]);
        Log::spy();
        $job = (new SendEvents([Hub::event('goal.deleted', 'goal', 1, 1, null)]))->withFakeQueueInteractions();

        $job->handle();

        $job->assertNotReleased();
        $job->assertNotFailed();
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'refused events'));
    }

    public function test_level_three_without_app_token_uses_client_credentials(): void
    {
        config(['hub-client.app_token' => null]);
        Http::fake([
            self::HUB.'/oauth/token' => Http::response(['access_token' => 'cc-token', 'expires_in' => 900]),
            self::HUB.'/api/v1/events' => Http::response(null, 202),
        ]);

        (new SendEvents([Hub::event('goal.deleted', 'goal', 1, 1, null)]))->withFakeQueueInteractions()->handle();

        Http::assertSent(fn ($r) => $r->url() === self::HUB.'/oauth/token' && $r['grant_type'] === 'client_credentials' && $r['scope'] === 'events:publish');
        Http::assertSent(fn ($r) => $r->url() === self::HUB.'/api/v1/events' && $r->hasHeader('Authorization', 'Bearer cc-token'));
    }

    public function test_a_retry_after_from_the_hub_is_respected_when_it_is_longer_than_our_own_rhythm(): void
    {
        Http::fake([self::HUB.'/*' => Http::response(null, 429, ['Retry-After' => '900'])]);
        $job = (new SendEvents([Hub::event('goal.deleted', 'goal', 1, 1, null)]))->withFakeQueueInteractions();

        $job->handle();

        $job->assertReleased(900);
    }

    public function test_a_short_or_unreadable_retry_after_never_shortens_our_own_rhythm(): void
    {
        foreach (['5', 'soon', ''] as $header) {
            Http::fake([self::HUB.'/*' => Http::response(null, 503, ['Retry-After' => $header])]);
            $job = (new SendEvents([Hub::event('goal.deleted', 'goal', 1, 1, null)]))->withFakeQueueInteractions();

            $job->handle();

            $job->assertReleased(60);
        }
    }
}
