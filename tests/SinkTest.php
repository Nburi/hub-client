<?php

namespace NothingToDo\HubClient\Tests;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use NothingToDo\HubClient\Http\Controllers\SinkController;
use NothingToDo\HubClient\WebhookSignature;

class SinkTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        TestAgendaSink::$stored = [];
        Route::hubSink('/api/hub/sinks/agenda-entries', TestAgendaSink::class);
    }

    private function deliver(string $method, string $linkId, array $event, ?int $timestamp = null, ?string $secret = null)
    {
        $body = json_encode($event);
        $id = 'msg_'.$linkId;
        $timestamp ??= time();

        return $this->call($method, "/api/hub/sinks/agenda-entries/{$linkId}", [], [], [], [
            'HTTP_WEBHOOK_ID' => $id,
            'HTTP_WEBHOOK_TIMESTAMP' => (string) $timestamp,
            'HTTP_WEBHOOK_SIGNATURE' => WebhookSignature::sign($secret ?? config('hub-client.webhook_secret'), $id, $timestamp, $body),
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $body);
    }

    private function event(array $data = [], string $sub = '42'): array
    {
        return [
            'specversion' => '1.0', 'id' => '01JB', 'source' => 'https://voci.example.test', 'type' => 'goal.upserted',
            'subject' => 'goal/17', 'hubuser' => $sub,
            'data' => $data + ['title' => 'Voci-Test Unit 5', 'start' => '2026-10-14', 'kind' => 'exam'],
        ];
    }

    public function test_signed_upsert_and_delete(): void
    {
        $user = User::factory()->create(['hub_sub' => '42']);

        $this->deliver('PUT', 'link_1', $this->event())->assertNoContent();
        $this->assertSame('Voci-Test Unit 5', TestAgendaSink::$stored['link_1']['title']);
        $this->assertSame($user->id, TestAgendaSink::$stored['link_1']['user']);

        // Same link again = update, not a second entry.
        $this->deliver('PUT', 'link_1', $this->event(['title' => 'Unit 5 – verschoben']))->assertNoContent();
        $this->assertCount(1, TestAgendaSink::$stored);

        $this->deliver('DELETE', 'link_1', ['hubuser' => '42'])->assertNoContent();
        $this->deliver('DELETE', 'link_1', ['hubuser' => '42'])->assertNotFound();
    }

    public function test_wrong_signature_or_old_timestamp_is_refused(): void
    {
        User::factory()->create(['hub_sub' => '42']);

        $this->deliver('PUT', 'link_1', $this->event(), secret: 'whsec_'.base64_encode('falsch'))->assertUnauthorized();
        $this->deliver('PUT', 'link_1', $this->event(), timestamp: time() - 600)->assertUnauthorized();
        $this->put('/api/hub/sinks/agenda-entries/link_1', $this->event())->assertUnauthorized();
        $this->assertSame([], TestAgendaSink::$stored);
    }

    public function test_data_that_does_not_fit_answers_422_with_the_reason(): void
    {
        User::factory()->create(['hub_sub' => '42']);

        $this->deliver('PUT', 'link_1', $this->event(['start' => 'irgendwann']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('start');
    }

    public function test_unknown_hub_user_is_422(): void
    {
        $this->deliver('PUT', 'link_1', $this->event(sub: '999'))->assertStatus(422);
    }

    public function test_signature_matches_the_standard_webhooks_reference_vector(): void
    {
        // From the Standard Webhooks spec test suite.
        $this->assertSame(
            'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=',
            WebhookSignature::sign('whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', 'msg_p5jXN8AQM9LWM0D4loKWxJek', 1614265330, '{"test": 2432232314}'),
        );
    }
}

class TestAgendaSink extends SinkController
{
    public static array $stored = [];

    protected function upsert(string $linkId, array $data, Model $user, array $event): void
    {
        if (strtotime($data['start']) === false) {
            throw ValidationException::withMessages(['start' => 'Das Datum ist ungültig.']);
        }

        self::$stored[$linkId] = ['title' => $data['title'], 'user' => $user->getKey()];
    }

    protected function delete(string $linkId, Model $user, array $event): bool
    {
        $existed = isset(self::$stored[$linkId]);
        unset(self::$stored[$linkId]);

        return $existed;
    }
}
