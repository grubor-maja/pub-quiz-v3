# Tajne, deploy i upozorenja

## Gde su tajne

| Tajna | Gde u GitHub-u | Ko je koristi |
|---|---|---|
| APIFY_TOKEN, GEMINI_API_KEY, SYNC_API_KEY, MAIL_PASSWORD | Environment `production` i `staging` | deploy i apply-secrets ih upisuju u `.env.prod` / `.env.staging` |
| DISCORD_WEBHOOK_URL | repo | svi workflowi + `.env` (Laravel, server-watch) |
| CLAUDE_CODE_OAUTH_TOKEN | repo (`/install-github-app`) | data-audit, claude-review |
| SERVER_HOST, SERVER_USER, SERVER_SSH_KEY | repo | SSH iz Actions-a |

Ostale vrednosti (APP_URL, DB_*, APP_KEY...) ostaju samo u `.env` fajlovima na serveru i menjaju se ručno.

## Rotacija tokena (Maja)

```powershell
.\scripts\secret.ps1 APIFY_TOKEN                 # produkcija: posle toga Approve u GitHub app-u
.\scripts\secret.ps1 APIFY_TOKEN -Env staging
.\scripts\secret.ps1 GEMINI_API_KEY -Env both
.\scripts\secret.ps1 DISCORD_WEBHOOK_URL
```
Workflow `apply-secrets`: upis u `.env` (stara kopija u `~/backups/env`), recreate backend
(+scheduler), provera Apify/Gemini/API, Discord poruka.

Jednom, za prenos postojećih tajni sa servera u GitHub: `.\scripts\secrets-import.ps1`.

## Release

`/release` u Claude-u → PR `dev → master` + auto-merge → CI → deploy čeka **Approve**
(GitHub app → Actions → Review deployments) → backup baze → build → migrate → health check →
Discord.

## Claude i server

- `~/.ssh/claude_ops` je u `authorized_keys` sa `command="bash ~/claude-gate/claude-gate.sh"`:
  taj ključ ne može da dobije shell, samo komande sa spiska (`ssh koznagde-ops help`). Sav izlaz
  prolazi kroz `redact`, koji menja svaku vrednost tajne iz `.env` fajlova u `***IME***`.
- Kapija se ažurira samo ručno: `bash scripts/server/install-gate.sh` (koristi `koznagde-deploy`).
  Push na `dev` je ne menja.
- Log svih Claude komandi na serveru: `~/claude-gate/gate.log`.

## Upozorenja (Discord)

| Šta | Izvor | Koliko često |
|---|---|---|
| Sajt/API ne radi, pa proradi | `.github/workflows/health.yml` (issue `outage` čuva stanje) | na 10 min |
| Deploy prod (uspeh/pad), test (samo pad) | `deploy.yml` | po deployu |
| Tajne primenjene / nisu | `apply-secrets.yml` | po rotaciji |
| Sync pao ili delimično (401/402...) | Laravel `DiscordAlert` | odmah, ista greška najviše na 6h |
| Greška 500 / pad komande | Laravel exception reporter | odmah, ista najviše na 1h |
| Disk ≥ 85%, kontejner pao/restartovao, backup star > 26h | `~/claude-gate/server-watch.sh` (cron) | na 15 min, samo promene |
| Podaci: organizacija bez kvizova, fale adrese/koordinate, otkazivanje bez poklapanja, izmenjen post | `data-audit.yml` + `quizzes:audit` | svaki dan 07:45 |

Isključivanje: obrisati `DISCORD_WEBHOOK_URL` iz GitHub-a i `.env`; sve radi dalje, samo bez poruka.
