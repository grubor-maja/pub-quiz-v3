<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Services\Audit;
use App\Services\Extraction\OrganizationProfiler;
use App\Services\QuizExtractionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Adding an organization used to mean an SSH session and a tinker one-liner,
 * which is also why the production database ended up with different slugs from
 * the local one. This puts it behind a form.
 */
class AdminOrganizationController extends Controller
{
    /**
     * Fields only a site admin may change. The slug is the public URL and the
     * handle decides what the scraper reads, so a mistake in either reaches
     * well past the organization's own page.
     */
    private const ADMIN_ONLY_FIELDS = ['slug', 'instagram_handle'];

    public function index(Request $request): JsonResponse
    {
        $ids = $request->user()->manageableOrganizationIds();

        $orgs = Organization::withCount('quizzes')
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->orderBy('name')
            ->get()
            // The extraction defaults are hidden from the public API, but this
            // is the one place they need to be visible and editable.
            ->makeVisible([
                'default_location', 'default_address', 'default_quiz_time',
                'default_entry_fee', 'default_contact_phone',
                'default_min_team_members', 'default_max_team_members',
            ]);

        return response()->json($orgs);
    }

    /**
     * Proposes an organization from an Instagram handle. Writes nothing: the
     * default_* values it guesses apply to every quiz scraped afterwards, so a
     * wrong one corrupts the future quietly. A human confirms first.
     */
    public function preview(Request $request, OrganizationProfiler $profiler): JsonResponse
    {
        $data = $request->validate([
            'instagram_handle' => ['required', 'string', 'max:255', 'regex:/^@?[A-Za-z0-9._]+$/'],
        ]);

        try {
            return response()->json($profiler->profile($data['instagram_handle']));
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Runs the real extraction against a handle and returns what it would
     * create, without saving. Lets a new organization be checked before it is
     * trusted with the daily sync, which is where a bad configuration would
     * otherwise surface as quizzes quietly not appearing.
     */
    public function testSync(Request $request, QuizExtractionService $extractor): JsonResponse
    {
        $data = $request->validate([
            'instagram_handle' => ['required', 'string', 'max:255', 'regex:/^@?[A-Za-z0-9._]+$/'],
            'slug' => ['nullable', 'string', 'max:255'],
            'default_location' => ['nullable', 'string', 'max:255'],
            'default_address' => ['nullable', 'string', 'max:255'],
            'default_quiz_time' => ['nullable', 'date_format:H:i'],
            'default_entry_fee' => ['nullable', 'integer'],
            'default_contact_phone' => ['nullable', 'string', 'max:255'],
            'default_min_team_members' => ['nullable', 'integer'],
            'default_max_team_members' => ['nullable', 'integer'],
        ]);

        $handle = ltrim($data['instagram_handle'], '@');

        // An unsaved model, so the defaults being tried out do not touch the
        // database and the per-organization extractor is still selected by slug.
        $org = new Organization($data);
        $org->slug = $data['slug'] ?? 'preview';
        $org->name = $handle;
        $org->instagram_handle = $handle;

        $apify = app(\App\Services\ApifyService::class);
        $posts = $apify->withContext('admin_preview')->fetchPostsForHandle($handle, 4);

        if ($posts === [] && $apify->lastRestriction() !== null) {
            return response()->json([
                'message' => "Nalog @{$handle} je na Instagramu oznacen kao 18+, pa se njegove objave "
                    . 'ne vide bez prijave. Scraper ih ne moze dobaviti. '
                    . 'Zamoli organizatora da skine to ogranicenje, a do tada kvizove unesi rucno.',
            ], 422);
        }

        if ($posts === []) {
            return response()->json([
                'message' => "Scraper nije vratio nijednu objavu za @{$handle}. "
                    . 'Nalog je vidljiv, ali Instagram trenutno ne daje njegove objave scraperu. '
                    . 'Probaj ponovo kasnije, ili dodaj organizaciju rucno pa kvizove unesi kroz admin.',
            ], 422);
        }

        $results = [];
        foreach ($posts as $post) {
            $postDate = isset($post['timestamp'])
                ? date('Y-m-d', strtotime((string) $post['timestamp']))
                : now()->format('Y-m-d');

            try {
                $candidates = $extractor->extract(
                    $org,
                    (string) ($post['caption'] ?? ''),
                    $postDate,
                    $post['displayUrl'] ?? null,
                    $post['carouselImages'] ?? []
                );
            } catch (\Throwable $e) {
                $candidates = [];
            }

            $results[] = [
                'posted_at' => $postDate,
                'caption' => mb_substr(preg_replace('/\s+/', ' ', (string) ($post['caption'] ?? '')), 0, 140),
                'quizzes' => array_map(fn ($c) => [
                    'title' => $c['title'] ?? null,
                    'quiz_date' => $c['quiz_date'] ?? null,
                    'quiz_time' => $c['quiz_time'] ?? null,
                    'location' => $c['location'] ?? null,
                    'entry_fee' => $c['entry_fee'] ?? null,
                ], $candidates),
            ];
        }

        return response()->json([
            'posts' => $results,
            'total_quizzes' => array_sum(array_map(fn ($r) => count($r['quizzes']), $results)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        $data['slug'] = $this->uniqueSlug($data['slug'] ?? $data['name']);
        $data['dragon_color'] ??= $this->freeDragonColor();

        $org = Organization::create($data);
        Audit::record('organization.created', $org, Audit::snapshot($org));

        return response()->json($org, 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $ids = $user->manageableOrganizationIds();
        $org = Organization::when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->findOrFail($id);
        $data = $request->validate($this->rules(partial: true, ignoreId: $id));

        if (! $user->isAdmin()) {
            $data = array_diff_key($data, array_flip(self::ADMIN_ONLY_FIELDS));
        }

        // Changing a slug changes the organization's public URL, so it is only
        // touched when explicitly sent, never derived from a renamed title.
        if (isset($data['slug'])) {
            $data['slug'] = $this->uniqueSlug($data['slug'], $id);
        }

        $before = $org->getRawOriginal();
        $org->update($data);
        $changes = Audit::diff($org, $before);
        if ($changes !== []) {
            Audit::record('organization.updated', $org, $changes);
        }

        return response()->json($org->fresh());
    }

    public function destroy(string $id): JsonResponse
    {
        $org = Organization::withCount('quizzes')->findOrFail($id);

        // Quizzes cascade on delete, so removing an organization silently takes
        // its whole history with it. That needs saying out loud rather than
        // happening behind a single click.
        if ($org->quizzes_count > 0) {
            return response()->json([
                'message' => "Organizacija ima {$org->quizzes_count} kvizova. Obrisi ih prvo ili ih prebaci na drugu organizaciju.",
            ], 422);
        }

        Audit::record('organization.deleted', $org, Audit::snapshot($org));
        $org->delete();

        return response()->json(['message' => 'Organizacija obrisana.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $partial = false, ?string $ignoreId = null): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'min:2', 'max:255'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^[a-z0-9-]+$/'],
            'instagram_handle' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9._]+$/'],
            'logo_url' => ['nullable', 'string', 'max:2000', 'regex:' . AdminQuizController::SAFE_URL],
            'description' => ['nullable', 'string'],
            'default_location' => ['nullable', 'string', 'max:255'],
            'default_address' => ['nullable', 'string', 'max:255'],
            'default_quiz_time' => ['nullable', 'date_format:H:i'],
            'default_entry_fee' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'default_contact_phone' => ['nullable', 'string', 'max:255'],
            'default_min_team_members' => ['nullable', 'integer', 'min:1', 'max:255'],
            'default_max_team_members' => ['nullable', 'integer', 'min:1', 'max:255'],
            'dragon_color' => ['sometimes', 'string', Rule::in(Organization::DRAGON_COLORS)],
            'dragon_prop' => ['sometimes', 'string', Rule::in(Organization::DRAGON_PROPS)],
            'dragon_shirt' => ['sometimes', 'string', Rule::in(Organization::DRAGON_SHIRTS)],
        ];
    }

    /**
     * The first color no organization uses yet, so a new organization's dragon
     * is told apart from the others even when the admin does not pick one.
     */
    private function freeDragonColor(): string
    {
        $used = Organization::pluck('dragon_color')->all();
        foreach (Organization::DRAGON_COLORS as $color) {
            if (! in_array($color, $used, true)) {
                return $color;
            }
        }

        return Organization::DRAGON_COLORS[count($used) % count(Organization::DRAGON_COLORS)];
    }

    private function uniqueSlug(string $value, ?string $ignoreId = null): string
    {
        $base = Str::slug($value);
        $base = $base !== '' ? $base : 'organizacija';
        $slug = $base;
        $n = 1;

        while (Organization::where('slug', $slug)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists()) {
            $slug = "{$base}-{$n}";
            $n++;
        }

        return $slug;
    }
}
