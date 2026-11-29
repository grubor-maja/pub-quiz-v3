<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Quiz;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** What a crawler reads in the served HTML: titles, descriptions, Event markup. */
class SeoPagesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response('<!doctype html><html><head><title>x</title></head><body><div id="root"></div></body></html>')]);
        $this->org = Organization::create(['name' => 'Pab Kviz 8x8', 'slug' => 'pab-kviz-8x8', 'dragon_color' => 'lime']);
    }

    private function quiz(string $slug, string $date, ?string $time, array $attrs = []): Quiz
    {
        return Quiz::create(array_merge([
            'organization_id' => $this->org->id, 'title' => 'HITOVI 21. VEKA', 'slug' => $slug,
            'quiz_date' => $date, 'quiz_time' => $time, 'status' => 'published',
            'location' => 'Nosati pub', 'city' => 'Beograd', 'entry_fee' => 400,
        ], $attrs));
    }

    private function eventJsonLd(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
        foreach ($m[1] as $json) {
            $data = json_decode($json, true);
            if (($data['@type'] ?? null) === 'Event') {
                return $data;
            }
        }
        $this->fail('No Event JSON-LD on the page.');
    }

    public function test_home_page_leads_with_the_brand(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Ko Zna Gde – pab kvizovi u Srbiji</title>', $html);
        $this->assertStringContainsString('Ko zna gde je pab kviz večeras?', $html);
    }

    public function test_quiz_page_names_the_kind_of_event_and_the_city(): void
    {
        $this->quiz('hitovi', '2026-12-03', '19:45:00');

        $html = $this->get('/kvizovi/hitovi')->assertOk()->getContent();

        $this->assertStringContainsString('<title>HITOVI 21. VEKA, Pab Kviz 8x8 · Beograd | Ko Zna Gde</title>', $html);
        $this->assertStringContainsString('HITOVI 21. VEKA – pab kviz u organizaciji Pab Kviz 8x8.', $html);
        $this->assertStringContainsString('Nosati pub, Beograd.', $html);
        $this->assertStringContainsString('Kotizacija: 400 din.', $html);
    }

    public function test_event_start_uses_belgrades_offset_for_that_day(): void
    {
        $this->quiz('zima', '2026-12-03', '19:45:00');
        $this->quiz('leto', '2027-07-01', '20:30:00');

        $this->assertSame('2026-12-03T19:45:00+01:00', $this->eventJsonLd($this->get('/kvizovi/zima')->getContent())['startDate']);
        $this->assertSame('2027-07-01T20:30:00+02:00', $this->eventJsonLd($this->get('/kvizovi/leto')->getContent())['startDate']);
    }

    public function test_event_without_a_time_gives_the_date_only(): void
    {
        $this->quiz('bez-vremena', '2026-12-04', null);

        $this->assertSame('2026-12-04', $this->eventJsonLd($this->get('/kvizovi/bez-vremena')->getContent())['startDate']);
    }

    public function test_organization_page_title_says_what_is_on_it(): void
    {
        $html = $this->get('/organizacije/pab-kviz-8x8')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Pab Kviz 8x8 – pab kvizovi, termini i lokacije | Ko Zna Gde</title>', $html);
    }
}
