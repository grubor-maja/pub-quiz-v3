---
name: deploy-check
description: Proverava stanje koznagde.rs posle deploya ili kad nešto ne radi - da li stranice i API vraćaju 200, da li su svi kontejneri (prod, test, ops) up, koliko ima 4xx/5xx odgovora i na kojim adresama, Laravel greške, disk i memorija, koji je commit na serveru i da li je poslednji GitHub Actions deploy prošao, i da li test/ops mogu da se zaobiđu mimo Cloudflare-a. Koristi kad korisnica kaže da sajt ne radi, da dobija 500/502/timeout, pita "je l prošao deploy", "je l sve up", ili posle push-a na dev/master. NE koristi za Instagram sync i nove kvizove (to je scraper-health), niti da sam deployuješ, restartuješ ili menjaš server.
---

# Deploy check

Cilj: jedan pregled koji kaže **da li je sve gore i zdravo**, a ako nije, **šta je palo i od kada**.
Skill samo čita. Ne restartuje, ne deployuje, ne menja fajlove ni bazu.

## Koraci

1. Pokreni skriptu. Podrazumevani prozor logova je 1h; posle prijave problema koji traje duže uzmi `24h`:
   ```bash
   bash .claude/skills/deploy-check/scripts/check.sh
   bash .claude/skills/deploy-check/scripts/check.sh 24h
   ```
2. Svaki red sa `!!` je odstupanje od očekivanog. Počni od njih.
3. Za svako odstupanje smeš da pogledaš dublje, samo čitanjem:
   - logovi jednog kontejnera: `ssh koznagde-ops logs <ime> 1h`
   - Laravel log: `ssh koznagde-ops laravel-log prod 200`
   - konfiguracija bez tajni: `ssh koznagde-ops env-inspect prod`
   - sve što server dozvoljava: `ssh koznagde-ops help` (kapija `scripts/server/claude-gate.sh`, samo čitanje)
   - neuspeo deploy: `gh run view <id> --log-failed`
   - konkretan 5xx: isti zahtev ponovi sa `curl -s -D -` i pogledaj Laravel log u tom trenutku
4. Javi rezultat u formatu ispod. Popravku **predloži** i reci da li je hitna; ne izvršavaj je.

## Spisak provera i šta je normalno

| Provera | Normalno | Ako nije |
|---|---|---|
| `koznagde.rs/`, `/api/quizzes`, `/api/organizations`, `/sitemap.xml` | 200, ispod ~1s | 502 = backend ili frontend kontejner ne radi; 5xx = greška u kodu (Laravel log); timeout = server ili Cloudflare |
| `/api/quizzes` broj kvizova | > 0 | 0 je posao za `scraper-health`, ne za deploy |
| `test.` i `ops.` kroz Cloudflare | 302 (Access login) | 200 = Access je isključen, **hitno** |
| `test.` i `ops.` direktno na IP | 403 | 200 = zaobilazi se Access, **hitno**; vidi `nginx/cloudflare-only.inc` |
| Kontejneri | svi `running`, mysql `healthy`, restarta 0 | `exited` ili restarti koji rastu = pad pri startu, pogledaj `docker logs` tog kontejnera |
| nginx | `active` | ništa ne radi spolja |
| 5xx u logovima | 0 | navedi adrese iz izlaza i koliko puta |
| 4xx | nešto 404 je normalno | prijavi samo ako se ponavlja ista prava adresa sajta (skeneri su već izbačeni) |
| Laravel ERROR danas | 0 ili malo | navedi poslednje poruke |
| Disk | ispod 85% | `docker image prune` predložiti, ne pokretati |
| Commit na serveru | `master` = poslednji merge na GitHub-u; staging = poslednji push na `dev` | deploy nije stigao ili je pao; vidi GitHub Actions |
| GitHub Actions | `success` | `failure` = pogledaj `gh run view --log-failed` |

## Poznato i normalno (ne prijavljivati kao grešku)

- 404 na `.env`, `.php`, `wp-`, `Dockerfile` i slične adrese su skeneri sa interneta.
- `(nema log fajlova)` za Laravel: log se do deploya volumena `logs_data` briše pri restartu kontejnera.
- Test nema scheduler; to nije pad.
- Commit na produkciji može da kasni za `dev` danima; to je namerno (merge u `master` radi korisnica).

## Primeri

**Ulaz:** "Dobijam 502 na sajtu"
**Izlaz:**
```
Sajt: NE RADI (od 14:05 UTC)
Uzrok: pubquiz-backend je exited (restarta 3); /api/* vraća 502, frontend radi.
Dokaz: docker logs pubquiz-backend -> "SQLSTATE[HY000] [2002] Connection refused"; pubquiz-mysql je restartovan u 14:04.
Predlog (hitno): sačekati da mysql bude healthy pa podići backend; uzrok restarta mysql-a proveriti u njegovom logu.
```

**Ulaz:** "Je l prošao deploy?" (posle push-a na dev)
**Izlaz:**
```
Deploy na test: PROŠAO
dev: success 17:00 "feat(ops): ..."; staging je na 006dfee; test.koznagde.rs 302 (Access), direktno 403.
Prod nije menjan (master 024503b od 14.11.).
Ništa ne treba.
```

## Format izveštaja

1. Prvi red: `Sajt: SVE OK` / `DELIMIČNO (<šta>)` / `NE RADI (<od kada>)`.
2. Za svako `!!`: šta, dokaz (kod, broj, poruka) i od kada.
3. Predlog popravke i da li je hitno.
4. Bez ponavljanja svih OK redova; dovoljno je "ostalo OK".
