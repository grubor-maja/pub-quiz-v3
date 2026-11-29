<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Quiz;
use App\Models\SyncRun;
use App\Services\DiscordAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The morning data audit (quizzes:audit) and the Discord alerts the app sends
 * on its own. Both feed the notifications Maja gets on her phone.
 */
class DataAuditAndAlertsTest extends TestCase
{
    use RefreshDatabase;

    private function org(string $name): Organization
    {
        return Organization::create([
            'name' => $name, 'slug' => Str::slug($name),
            'instagram_handle' => Str::slug($name, '_'), 'dragon_color' => 'lime',
        ]);
    }

    private function quiz(Organization $org, array $attrs = []): Quiz
    {
        $quiz = Quiz::create(array_merge([
            'organization_id' => $org->id,
            'title' => 'Kviz '.Str::random(6), 'slug' => 'kviz-'.Str::random(8),
            'quiz_date' => now()->addDays(3)->toDateString(), 'quiz_time' => '20:00',
            'location' => 'Bar', 'address' => 'Ulica 1', 'description' => 'Opis',
            'entry_fee' => 500, 'status' => 'published',
        ], $attrs));
        $quiz->forceFill(['latitude' => 44.8, 'longitude' => 20.4])->save();

        return $quiz;
    }

    private function audit(): array
    {
        Artisan::call('quizzes:audit', ['--json' => true]);

        return json_decode(Artisan::output(), true);
    }

    private function types(array $report): array
    {
        return array_column($report['findings'], 'severity', 'type');
    }

    public function test_clean_data_has_no_warnings(): void
    {
        $this->quiz($this->org('Inkvizitor'));
        SyncRun::create([
            'trigger' => 'scheduler', 'started_at' => now()->subHour(), 'finished_at' => now()->subHour(),
            'status' => 'ok', 'orgs_total' => 1, 'orgs_ok' => 1, 'orgs_failed' => 0, 'posts_fetched' => 12,
        ]);

        $report = $this->audit();

        $this->assertSame(1, $report['upcoming_published']);
        $this->assertArrayNotHasKey('warning', $report['counts']);
        $this->assertArrayNotHasKey('error', $report['counts']);
    }

    public function test_regular_organization_gone_quiet_is_a_warning(): void
    {
        $org = $this->org('Kvizoteka');
        foreach ([40, 30, 20] as $daysAgo) {
            $q = $this->quiz($org);
            $q->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
        }

        $types = $this->types($this->audit());

        $this->assertSame('warning', $types['org_stale'] ?? null);
    }

    public function test_organization_that_never_imported_is_only_info(): void
    {
        $this->org('Enigma');

        $this->assertSame('info', $this->types($this->audit())['org_never_imported'] ?? null);
    }

    public function test_missing_address_and_coordinates_are_flagged(): void
    {
        $quiz = $this->quiz($this->org('8x8'), ['address' => null]);
        $quiz->forceFill(['latitude' => null, 'longitude' => null])->save();

        $types = $this->types($this->audit());

        $this->assertSame('warning', $types['missing_address'] ?? null);
        $this->assertSame('warning', $types['missing_latitude'] ?? null);
    }

    public function test_past_published_quizzes_are_context_not_alarm(): void
    {
        $this->quiz($this->org('Arhiva'), ['quiz_date' => now()->subDays(5)->toDateString()]);

        $this->assertSame('info', $this->types($this->audit())['past_published'] ?? null);
    }

    public function test_failed_last_sync_is_an_error(): void
    {
        SyncRun::create([
            'trigger' => 'scheduler', 'started_at' => now()->subHour(), 'finished_at' => now()->subHour(),
            'status' => 'failed', 'orgs_total' => 4, 'orgs_ok' => 0, 'orgs_failed' => 4, 'posts_fetched' => 0,
            'error_summary' => 'Apify token nije važeći (401)',
        ]);

        $this->assertSame('error', $this->types($this->audit())['sync_failed'] ?? null);
    }

    public function test_discord_alert_is_sent_once_per_quiet_period(): void
    {
        config(['services.discord.webhook_url' => 'https://discord.test/webhook']);
        Http::fake(['discord.test/*' => Http::response('', 204)]);

        $this->assertTrue(DiscordAlert::send('error', 'Sync pao', 'detalji', dedupeKey: 'sync:failed'));
        $this->assertFalse(DiscordAlert::send('error', 'Sync pao', 'detalji', dedupeKey: 'sync:failed'));

        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r['embeds'][0]['title'], 'Sync pao'));
    }

    public function test_no_webhook_means_no_request(): void
    {
        config(['services.discord.webhook_url' => null]);
        Http::fake();

        $this->assertFalse(DiscordAlert::send('error', 'x', 'y'));
        Http::assertNothingSent();
    }

    public function test_discord_failure_never_throws(): void
    {
        config(['services.discord.webhook_url' => 'https://discord.test/webhook']);
        Http::fake(fn () => throw new ConnectionException('down'));

        $this->assertFalse(DiscordAlert::send('error', 'x', 'y'));
    }
}
