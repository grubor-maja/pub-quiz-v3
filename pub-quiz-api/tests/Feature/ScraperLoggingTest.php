<?php

namespace Tests\Feature;

use App\Jobs\SyncInstagramPosts;
use App\Models\ApifyCall;
use App\Models\Organization;
use App\Models\SyncRun;
use App\Services\QuizExtractionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Every Apify call leaves a row, and a run that cannot succeed says why and
 * stops early. Written after two weeks of silent 401s in November 2026.
 */
class ScraperLoggingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.apify.token' => 'test-token-never-logged',
            'services.apify.actor_id' => 'shu8hvrXbJbY3Eb9W',
        ]);

        foreach (['prvi', 'drugi', 'treci'] as $slug) {
            Organization::create([
                'name' => ucfirst($slug), 'slug' => $slug,
                'instagram_handle' => "kviz_{$slug}", 'dragon_color' => 'lime',
            ]);
        }

        // Extraction is not under test; it would otherwise call the LLM.
        $this->mock(QuizExtractionService::class)->shouldReceive('extract')->andReturn([]);
    }

    private function sync(): SyncRun
    {
        dispatch_sync(new SyncInstagramPosts(trigger: 'scheduler'));

        return SyncRun::sole();
    }

    public function test_a_successful_call_is_recorded_with_its_counts(): void
    {
        Http::fake(['api.apify.com/*' => Http::response([
            ['id' => '1', 'shortCode' => 'AAA', 'caption' => 'Kviz u petak'],
            ['id' => '2', 'shortCode' => 'BBB', 'caption' => 'Kviz u subotu'],
        ])]);

        $run = $this->sync();

        $this->assertSame('ok', $run->status);
        $this->assertSame('scheduler', $run->trigger);
        $this->assertSame(3, $run->orgs_ok);
        $this->assertSame(6, $run->posts_fetched);
        // The fake hands every account the same two posts; only the first sees them as new.
        $this->assertSame(2, $run->posts_skipped);
        $this->assertNotNull($run->finished_at);

        $call = ApifyCall::where('handle', 'kviz_prvi')->sole();
        $this->assertSame(ApifyCall::OK, $call->outcome);
        $this->assertSame('sync', $call->purpose);
        $this->assertSame($run->id, $call->sync_run_id);
        $this->assertSame(200, $call->http_status);
        $this->assertSame(2, $call->items_returned);
        $this->assertSame(2, $call->posts_kept);
        $this->assertSame(Organization::where('slug', 'prvi')->value('id'), $call->organization_id);
    }

    public function test_an_invalid_token_is_recorded_and_stops_the_run(): void
    {
        Http::fake(['api.apify.com/*' => Http::response([
            'error' => ['type' => 'user-or-token-not-found', 'message' => 'User was not found or authentication token is not valid'],
        ], 401)]);

        $run = $this->sync();

        // One call, not three: the others would only fail the same way.
        Http::assertSentCount(1);
        $call = ApifyCall::sole();
        $this->assertSame(ApifyCall::AUTH_FAILED, $call->outcome);
        $this->assertSame(401, $call->http_status);
        $this->assertStringContainsString('user-or-token-not-found', $call->error_message);
        $this->assertStringNotContainsString('test-token-never-logged', $call->error_message);

        $this->assertSame('failed', $run->status);
        $this->assertSame('Apify token nije važeći (401)', $run->error_summary);
        $this->assertSame(1, $run->orgs_failed);
    }

    public function test_spent_credit_is_recorded_as_no_credit(): void
    {
        Http::fake(['api.apify.com/*' => Http::response(['error' => ['type' => 'not-enough-usage', 'message' => 'Monthly usage exceeded']], 402)]);

        $run = $this->sync();

        $this->assertSame(ApifyCall::NO_CREDIT, ApifyCall::sole()->outcome);
        $this->assertSame('failed', $run->status);
        $this->assertSame('Apify kredit potrošen (402)', $run->error_summary);
    }

    public function test_a_timeout_is_recorded_and_the_run_carries_on(): void
    {
        Http::fake(function ($request) {
            if (str_contains((string) json_encode($request->data()), 'kviz_drugi')) {
                throw new ConnectionException('cURL error 28: Operation timed out after 300001 milliseconds');
            }

            return Http::response([['id' => '9', 'shortCode' => 'ZZZ', 'caption' => 'Kviz']]);
        });

        $run = $this->sync();

        $this->assertSame(3, ApifyCall::count());
        $this->assertSame(ApifyCall::TIMEOUT, ApifyCall::where('handle', 'kviz_drugi')->value('outcome'));
        $this->assertSame('partial', $run->status);
        $this->assertSame(2, $run->orgs_ok);
        $this->assertSame(1, $run->orgs_failed);
        $this->assertStringContainsString('@kviz_drugi: timeout', $run->error_summary);
    }

    public function test_a_server_error_is_recorded_as_http_error(): void
    {
        Http::fake(['api.apify.com/*' => Http::response('Bad gateway', 502)]);

        $run = $this->sync();

        $this->assertSame(3, ApifyCall::where('outcome', ApifyCall::HTTP_ERROR)->count());
        $this->assertSame('failed', $run->status);
    }

    public function test_status_command_shows_runs_and_calls(): void
    {
        Http::fake(['api.apify.com/*' => Http::response([], 401)]);
        $this->sync();

        $this->artisan('scraper:status')
            ->expectsOutputToContain('Apify token nije')
            ->expectsOutputToContain('@kviz_prvi')
            ->assertSuccessful();
    }
}
