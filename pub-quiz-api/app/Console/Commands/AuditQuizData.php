<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\Quiz;
use App\Models\SyncRun;
use App\Support\LocalDate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Is the data on the site still trustworthy? Plain queries, no AI, read-only.
 *
 * Run every morning by .github/workflows/data-audit.yml after the 07:00 sync;
 * the workflow sends the findings to Discord and a GitHub issue. Each finding
 * has a severity: "error" and "warning" are worth a message, "info" is context
 * (e.g. the archive of past quizzes, which is kept on purpose).
 *
 *   php artisan quizzes:audit            readable table
 *   php artisan quizzes:audit --json     for the workflow
 */
class AuditQuizData extends Command
{
    protected $signature = 'quizzes:audit
                            {--json : Machine-readable output}
                            {--stale-days=10 : An organization with no new quiz for this many days is flagged}
                            {--log-days=2 : How many days of laravel.log to scan for warnings}';

    protected $description = 'Report stale, incomplete or suspicious quiz data (read-only)';

    /** @var array<int, array<string, mixed>> */
    private array $findings = [];

    public function handle(): int
    {
        $today = LocalDate::today();

        $this->checkSync();
        $this->checkStaleOrganizations((int) $this->option('stale-days'));
        $this->checkIncomplete($today);
        $this->checkPastPublished($today);
        $this->checkLogWarnings((int) $this->option('log-days'));

        $summary = [
            'env' => config('app.env'),
            'generated_at' => now()->toIso8601String(),
            'upcoming_published' => Quiz::where('status', 'published')->whereDate('quiz_date', '>=', $today)->count(),
            'counts' => collect($this->findings)->countBy('severity')->all(),
            'findings' => $this->findings,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return 0;
        }

        $this->info("Nadolazećih objavljenih kvizova: {$summary['upcoming_published']}");
        if ($this->findings === []) {
            $this->info('Nema nalaza.');

            return 0;
        }
        $this->table(
            ['Nivo', 'Tip', 'Organizacija', 'Poruka'],
            collect($this->findings)->map(fn ($f) => [$f['severity'], $f['type'], $f['organization'] ?? '-', $f['message']])->all()
        );

        return 0;
    }

    private function add(string $severity, string $type, string $message, ?string $organization = null, array $extra = []): void
    {
        $this->findings[] = array_merge(compact('severity', 'type', 'organization', 'message'), $extra);
    }

    /** The scheduler runs the sync daily at 07:00; anything older than ~26h means it did not. */
    private function checkSync(): void
    {
        if (! Schema::hasTable('sync_runs')) {
            return;
        }

        $last = SyncRun::orderByDesc('started_at')->first();
        if (! $last) {
            $this->add('warning', 'sync_never_ran', 'U sync_runs nema nijednog synca.');

            return;
        }

        $hours = (int) $last->started_at->diffInHours(now());
        // Only production has a scheduler; on test the sync is run by hand.
        if (config('app.env') === 'production' && $hours > 26) {
            $this->add('error', 'sync_stale', "Poslednji sync je bio pre {$hours}h ({$last->started_at->format('d.m. H:i')}). Scheduler verovatno ne radi.");
        }
        if (in_array($last->status, ['failed', 'partial'], true)) {
            $this->add($last->status === 'failed' ? 'error' : 'warning', 'sync_failed',
                "Poslednji sync: {$last->status}. ".($last->error_summary ?? ''));
        }
    }

    /**
     * An organization that used to post regularly and has gone quiet. Ones
     * that never produced a quiz in the last 60 days are listed as info only:
     * that is a known gap (or a new organization), not something that broke.
     */
    private function checkStaleOrganizations(int $staleDays): void
    {
        $orgs = Organization::whereNotNull('instagram_handle')->get();

        foreach ($orgs as $org) {
            $lastCreated = Quiz::where('organization_id', $org->id)->max('created_at');
            $recent = Quiz::where('organization_id', $org->id)
                ->where('created_at', '>=', now()->subDays(60))
                ->count();

            if (! $lastCreated) {
                $this->add('info', 'org_never_imported', 'Organizacija nema nijedan kviz.', $org->name);

                continue;
            }

            $days = (int) now()->diffInDays($lastCreated, absolute: true);
            if ($days > $staleDays && $recent >= 2) {
                $this->add('warning', 'org_stale',
                    "Nema novog kviza {$days} dana (poslednji dodat ".date('d.m.', strtotime((string) $lastCreated)).'), a ranije je objavljivala redovno.',
                    $org->name, ['days' => $days]);
            } elseif ($days > $staleDays) {
                $this->add('info', 'org_quiet', "Nema novog kviza {$days} dana.", $org->name, ['days' => $days]);
            }
        }
    }

    /** Upcoming published quizzes a visitor would find something missing on. */
    private function checkIncomplete(string $today): void
    {
        $fields = [
            'address' => ['warning', 'bez adrese'],
            'latitude' => ['warning', 'bez koordinata (nema ih na mapi)'],
            'entry_fee' => ['info', 'bez cene'],
            'description' => ['info', 'bez opisa'],
        ];

        $upcoming = Quiz::with('organization:id,name')
            ->where('status', 'published')
            ->whereDate('quiz_date', '>=', $today)
            ->get();

        foreach ($upcoming->groupBy(fn ($q) => $q->organization?->name ?? '?') as $orgName => $quizzes) {
            foreach ($fields as $field => [$severity, $label]) {
                $missing = $quizzes->filter(fn ($q) => $q->{$field} === null || $q->{$field} === '');
                if ($missing->isEmpty()) {
                    continue;
                }
                $this->add($severity, "missing_{$field}",
                    "{$missing->count()} od {$quizzes->count()} nadolazećih {$label}.",
                    $orgName,
                    ['quizzes' => $missing->take(5)->map(fn ($q) => $q->slug)->values()->all()]);
            }
        }
    }

    /** Past quizzes stay "published" on purpose (the archive); reported for context only. */
    private function checkPastPublished(string $today): void
    {
        $count = Quiz::where('status', 'published')->whereDate('quiz_date', '<', $today)->count();
        if ($count > 0) {
            $this->add('info', 'past_published', "{$count} prošlih kvizova ima status published (arhiva; sajt ih ne prikazuje kao nadolazeće).");
        }
    }

    /**
     * Warnings the sync leaves in laravel.log that nothing else surfaces:
     * a cancellation that matched no quiz, and a post edited after import.
     */
    private function checkLogWarnings(int $days): void
    {
        $path = storage_path('logs/laravel.log');
        if (! is_file($path)) {
            return;
        }

        // The last 2 MB is more than two days of this app's logging.
        $size = filesize($path);
        $fh = fopen($path, 'r');
        fseek($fh, max(0, $size - 2_000_000));
        $tail = stream_get_contents($fh);
        fclose($fh);

        $since = now()->subDays($days)->format('Y-m-d');
        $patterns = [
            'cancellation_unmatched' => ['cancellation with no matching quiz', 'warning', 'Otkazivanje na Instagramu nije pronašlo kviz kod nas (kviz možda i dalje stoji kao aktivan).'],
            'caption_changed' => ['caption changed after import', 'warning', 'Organizator je izmenio objavu posle uvoza; izmena nije preneta na sajt.'],
        ];

        foreach ($patterns as $type => [$needle, $severity, $message]) {
            $hits = [];
            foreach (explode("\n", $tail) as $line) {
                if (! str_contains($line, $needle)) {
                    continue;
                }
                if (preg_match('/^\[(\d{4}-\d{2}-\d{2})/', $line, $m) && $m[1] < $since) {
                    continue;
                }
                if (preg_match('/for (\S+)/', $line, $id)) {
                    $hits[$id[1]] = true;
                } else {
                    $hits[md5($line)] = true;
                }
            }
            if ($hits !== []) {
                $this->add($severity, $type, count($hits).'x u poslednjih '.$days.' dana. '.$message, null,
                    ['posts' => array_slice(array_keys($hits), 0, 5)]);
            }
        }
    }
}
