# pub-quiz-v3 (koznagde.rs)

Agregator pub kvizova u Srbiji: kvizovi se svako jutro povlače sa Instagram naloga organizatora.
Backend: PHP 8.3 + Laravel 13 | Frontend: React 19 + TypeScript + Vite + Tailwind 4 | MySQL 8.
**Većina posetilaca je na telefonu: mobilni prikaz je glavni prikaz.**

## Struktura

```
pub-quiz-api/        Laravel API (+ SEO stranice za botove, PageController)
pub-quiz-ui/         React SPA
docker/              Dockerfile-ovi (dev + prod), nginx za frontend
nginx/               configi za server (koznagde.rs, test., ops.)
scripts/             backup baze, secret.ps1 (tajne), server/ (claude-gate, env-upsert, Discord)
.github/workflows/   CI + deploy, apply-secrets, health, data-audit, claude-review
docs/ops/            ručne procedure (setup test servera, ops alati, tajne i deploy)
```

## Komande (lokalno, sve kroz Docker)

```bash
docker compose up -d                                              # frontend :5173, API :8080/api
docker compose exec backend php artisan test                      # svi backend testovi
docker compose exec backend php artisan test --filter=SeoPagesTest
docker compose exec backend ./vendor/bin/pint                     # PHP format (hook ga pušta sam)
cd pub-quiz-ui && npm run lint                                    # ESLint (ima 14 starih grešaka)
cd pub-quiz-ui && npm run build                                   # typecheck + build (isto kao CI)
docker compose exec backend php artisan quizzes:audit             # da li su podaci o kvizovima u redu
```
Lokalno PHP/Composer nisu instalirani, pa sve ide kroz kontejner.

## Pravila

- **Mobile-first.** Svaku UI izmenu proveri na 390px (agent `mobile-reviewer`): bez horizontalnog
  scrolla, tap mete ≥ 44px, tekst ≥ 14px, `MobileTabBar` ne sme da prekrije sadržaj.
- **Apify kredit je plaćen ($5/mesec).** Ne pokreći `instagram:sync`, `instagram:test-actor` ni
  sync API. Za testiranje ekstrakcije: `quizzes:add-from-caption --dry` (bez Apify-ja).
- **Tajne ne gledaš.** `.env*` (osim `.env.example`) i `~/.ssh` blokira hook. Konfiguracija:
  skill `env-inspect`. Nove ili rotirane tajne: Maja kuca `.\scripts\secret.ps1 <IME>`.
- **Produkcija se ne menja direktno.** Server je dostupan samo kroz `ssh koznagde-ops <komanda>`
  (samo čitanje, `ssh koznagde-ops help`). Promene idu kroz GitHub Actions: push na `dev` →
  test, `/release` → PR na `master` → Majin Approve → produkcija.
- Ne pushuj na `master`, bez force pusha. Radi se na `dev` (ili `feat/*`).
- Commit poruke: `type(scope): opis` na engleskom (`feat(scraper): ...`, `fix(nginx): ...`).
- Komentari u kodu objašnjavaju **zašto**, na engleskom, kao postojeći.

## Okruženja

| | Lokalno | Test | Produkcija |
|---|---|---|---|
| Sajt | http://localhost:5173 | https://test.koznagde.rs (Cloudflare Access) | https://koznagde.rs |
| API | http://localhost:8080/api | /api | /api |
| Grana | bilo koja | `dev` (auto deploy) | `master` (deploy čeka Approve) |
| Compose | docker-compose.yml | docker-compose.staging.yml | docker-compose.prod.yml |
| Kontejneri | pubquiz-* | pubquiz-staging-* | pubquiz-* |

Test nema scheduler (sync ručno). Ops alati (Adminer, Dozzle): `docs/ops/ops-alati.md`.

## Deploy, tajne i upozorenja (ukratko)

- Tajne (APIFY_TOKEN, GEMINI_API_KEY, SYNC_API_KEY, MAIL_PASSWORD) su u GitHub Environments
  `production`/`staging`. DISCORD_WEBHOOK_URL i CLAUDE_CODE_OAUTH_TOKEN su na nivou repoa. Deploy
  i `apply-secrets.yml` ih upisuju u `.env` na serveru (`scripts/server/env-upsert.sh`).
- Discord dobija: sajt pao/proradio (`health.yml`, na 10 min), deploy prošao/pao, sync pao
  (Laravel `DiscordAlert`), greška 500 u aplikaciji, disk/kontejneri/backup (`server-watch.sh`
  na serveru), nalaze jutarnjeg audita podataka (`data-audit.yml`).
- Claude u CI-ju koristi Majinu pretplatu, nikad API račun: data-audit (Haiku, samo kad ima
  nalaza), claude-review (samo na labelu `claude-review`).
- Detalji i procedure: `docs/ops/tajne-i-deploy.md`, `docs/ops/test-okruzenje.md`.

## API

```
GET  /api/quizzes                ?search= &org= &date_from= &date_to= &page=
                                 ?sort=datum|blizu|cena|novo (blizu traži lat i lng)  ?lat= &lng= &radius= (km)
GET  /api/quizzes/{slug}
GET  /api/organizations
GET  /api/organizations/{slug}
POST /api/instagram/sync         X-Api-Key: SYNC_API_KEY, throttle 5/min (troši Apify!)
```

## Uloge i admin

- Administrator sajta: `users.is_admin`, samo `php artisan user:make-admin {email}`. Vidi sve,
  plus Korisnici i Audit log.
- Administrator organizacije: red u `organization_user` (dodeljuje admin sajta na /admin/korisnici).
  Vidi samo svoje organizacije i kvizove; kvizove dodaje/menja/briše, organizaciju samo menja
  (ne slug ni instagram_handle).
- Scoping u kontrolerima kroz `User::manageableOrganizationIds()` (null = sve).
- Sve izmene kroz admin + prijave admina idu u `audit_logs` (`App\Services\Audit`). Scraper se ne
  beleži. Obrisan kviz se vraća iz audit loga („Vrati").

## Scraping

1. Scheduler 07:00 `instagram:sync`: Apify povuče poslednjih `APIFY_POST_LIMIT` (12) postova po organizaciji.
2. Postovi u `instagram_imports` (status pending). Već obrađen post se ne obrađuje ponovo; ako ga
   organizator izmeni, sync samo upiše upozorenje (`caption changed after import`) koje prijavljuje audit.
3. Gemini (`GEMINI_MODEL`) izvlači datum, vreme, lokaciju, cenu, otkazivanje; regex fallback.
4. Kviz `published`; otkazivanje prebacuje postojeći kviz u `cancelled`.
5. 07:15 `geocode:quizzes`, 07:30 `quizzes:prune-unannounced`, 07:45 GitHub `data-audit`.
Svaki sync: red u `sync_runs`, svaki Apify poziv u `apify_calls` (`php artisan scraper:status`).

## Data model

- **organizations**: id (UUID), name, slug, instagram_handle, logo_url, description,
  dragon_color/prop/shirt (boje u `pub-quiz-ui/src/lib/dragon.ts`), default_* (za ekstrakciju, skriveno)
- **quizzes**: id (UUID), organization_id, title, slug, description, quiz_date, quiz_time, location,
  address, city, latitude, longitude, entry_fee, min/max_team_members, contact_phone,
  cover_image_url, instagram_post_url, status (published/draft/completed/cancelled; prikazuje se published)
- **instagram_imports**: instagram_post_id (unique), short_code, caption, image_url, posted_at,
  raw_data, extracted_data, status (pending/processed/skipped/failed), error_message, quiz_id, organization_id
- **organization_user**, **audit_logs** (nikad se ne menja ni briše), **sync_runs**, **apify_calls**,
  **favorites**, **subscriptions**, **users**

## Claude Code u ovom repou

Skillovi (`.claude/skills/`): `deploy-check`, `scraper-health`, `env-inspect`, `rotate-secret`,
`extractor-case`, `release` (samo ručno `/release`). Agenti (`.claude/agents/`): `ops-doctor`,
`mobile-reviewer`, `extractor-tester`. Hookovi (`.claude/hooks/`): `protect-secrets`, `guard-prod`,
`format`. MCP (`.mcp.json`): Playwright (390x844), Context7 (aktuelna dokumentacija biblioteka).
