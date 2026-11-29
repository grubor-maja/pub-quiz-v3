<?php

namespace App\Console\Commands;

use App\Models\ApifyCall;
use App\Models\SyncRun;
use Illuminate\Console\Command;

/**
 * The last few sync runs and Apify calls, for a quick look over SSH:
 *   docker compose -f docker-compose.prod.yml exec backend php artisan scraper:status
 */
class ScraperStatus extends Command
{
    protected $signature = 'scraper:status
                            {--runs=10 : How many sync runs to show}
                            {--calls=20 : How many Apify calls to show}';

    protected $description = 'Show recent Instagram sync runs and Apify calls';

    public function handle(): int
    {
        $runs = SyncRun::orderByDesc('started_at')->limit((int) $this->option('runs'))->get();

        $this->info('Sync runs');
        $this->table(
            ['Started', 'Trigger', 'Status', 'Orgs ok/fail/all', 'Posts', 'New', 'Updated', 'Skipped', 'Took', 'Error'],
            $runs->map(fn (SyncRun $r) => [
                $r->started_at?->format('Y-m-d H:i'),
                $r->trigger,
                $r->status,
                "{$r->orgs_ok}/{$r->orgs_failed}/{$r->orgs_total}",
                $r->posts_fetched,
                $r->quizzes_created,
                $r->quizzes_updated,
                $r->posts_skipped,
                $r->finished_at ? $r->started_at->diffInSeconds($r->finished_at) . 's' : '-',
                mb_strimwidth((string) $r->error_summary, 0, 60, '…'),
            ])->all()
        );

        $calls = ApifyCall::orderByDesc('created_at')->limit((int) $this->option('calls'))->get();

        $this->newLine();
        $this->info('Apify calls');
        $this->table(
            ['When', 'Purpose', 'Handle', 'HTTP', 'Outcome', 'Items', 'Kept', 'ms', 'Error'],
            $calls->map(fn (ApifyCall $c) => [
                $c->started_at?->format('Y-m-d H:i:s'),
                $c->purpose,
                '@' . $c->handle,
                $c->http_status ?? '-',
                $c->outcome,
                $c->items_returned,
                $c->posts_kept,
                $c->duration_ms,
                mb_strimwidth((string) $c->error_message, 0, 60, '…'),
            ])->all()
        );

        return self::SUCCESS;
    }
}
