---
name: scraper-health
description: Proverava zdravlje Instagram scrapera na produkciji (ili testu) - da li Apify token važi i koliko je kredita potrošeno, poslednji syncovi, Apify greške (401/402/429), broj novih i nadolazećih kvizova po organizaciji, kvizovi bez opisa. Koristi kad korisnica kaže da nema novih kvizova, da "Zmaj nije našao ništa", da neka organizacija ne povlači kvizove, ili pita da li sync radi. NE koristi za izmene koda extractora, za dodavanje nove organizacije, niti za pokretanje synca.
---

# Scraper health

Cilj: za par minuta reći **da li scraper radi, a ako ne radi - zašto**, sa dokazom.
Ovaj skill samo čita. Ne pokreće sync, ne troši Apify kredit, ne menja bazu ni `.env`.

## Koraci

1. Pokreni skriptu (produkcija je podrazumevana, `test` za test okruženje):
   ```bash
   bash .claude/skills/scraper-health/scripts/check.sh
   bash .claude/skills/scraper-health/scripts/check.sh test
   ```
2. Pročitaj izlaz redom i odredi **jedno** stanje iz tabele ispod.
3. Ako stanje nije jasno iz skripte, smeš da pogledaš više (samo čitanje):
   - `ssh koznagde-ops scraper-status prod` (postoji kad je logovanje deployovano na tu granu)
   - konkretan post: `echo "SELECT caption, extracted_data, status, error_message FROM instagram_imports WHERE short_code='ABC'" | ssh koznagde-ops db prod`
   - da li kontejner vidi novi token: `ssh koznagde-ops env-inspect prod`
4. Javi rezultat u formatu ispod. Popravku **predloži**, ne izvršavaj je.

## Kako čitati rezultat

| Šta vidiš | Stanje | Šta predložiti |
|---|---|---|
| `users/me HTTP: 401` | Token ne važi | Korisnica uzme važeći token sa Apify naloga (Settings → API & Integrations) i pokrene `.\scripts\secret.ps1 APIFY_TOKEN` (skill `rotate-secret`). Workflow sam restartuje i proverava. |
| "kontejner koristi DRUGI token" ili `env-inspect` kaže "STARI .env" | `.env` je promenjen, kontejner nije restartovan | `gh workflow run apply-secrets.yml -f env=production` (čeka Majin Approve) |
| Potrošeno blizu ili iznad $5, ili `no_credit` / 402 | Nema kredita | Čekati novi ciklus (datum je u izlazu) ili smanjiti `APIFY_POST_LIMIT`. |
| `rate_limited` / 429 | Previše zahteva | Proveriti da li je sync pokretan više puta zaredom. |
| Token OK, ali `poslednji_uvoz` stariji od ~26h | Scheduler ne radi ili sync puca pre Apify-ja | Status `pubquiz-scheduler`, `schedule:list`, Laravel log. |
| Sve OK, ali jedna organizacija ima 0 novih | Problem u njihovim objavama ili extractoru | Pogledati njihove poslednje `instagram_imports` (skipped/failed i zašto). |
| `nadol_bez_opisa` visok samo kod 8x8 | Poznato: nedeljni raspored ne daje opis po kvizu | Nije kvar scrapera; to je posebna izmena extractora. |
| Sve OK i ima nadolazećih | Scraper radi | Ako sajt i dalje kaže "Zmaj nije našao ništa", to su filteri na sajtu ili frontend, pa `deploy-check`. |

## Poznati slučajevi (ne prijavljivati kao novu grešku)

- **Pab Kviz Enigma** ima 0 kvizova i nikad nije uvezen - otvoren problem, pominje se samo jednom.
- Jedan `pending` uvoz od 20.09.2026. je star i bezopasan.
- Na produkciji `sync_runs` i `apify_calls` ne postoje dok se `dev` ne merge-uje u `master`; tada se oslanjaj na `instagram_imports` i Laravel log.
- `laravel.log` se do deploya volumena `logs_data` briše pri svakom restartu kontejnera, pa prazan log ne znači da nije bilo grešaka.

## Primeri

**Ulaz:** "Zmaj nije našao ništa, opet ne radi scraper?"
**Izlaz:**
```
Scraper: NE RADI od 15.11.
Uzrok: Apify vraća 401 - token u .env.prod (apify_api_69ZL…NKTc) ne postoji ni na jednom nalogu.
Dokaz: users/me HTTP 401; poslednji uvoz 12.11.; nadolazećih kvizova 0.
Predlog: uzmi token sa naloga charming_toast, upiši ga u .env.prod, pa restart backend i scheduler.
```

**Ulaz:** "Da li sync radi?"
**Izlaz:**
```
Scraper: RADI.
Poslednji uvoz danas 07:00 za sve 4 aktivne organizacije; Apify $0.13 od $5 ovog ciklusa.
Nadolazećih kvizova: 29 (29.11. - 01.01.).
Napomena: 8x8 ima 9 nadolazećih bez opisa (poznato, nije kvar).
```

**Ulaz:** "Inkvizitor nema nove kvizove ove nedelje"
**Izlaz:** isto kao gore, ali fokus na red te organizacije i njene poslednje uvoze (status i razlog preskakanja), bez opšteg izveštaja o ostalima.

## Format izveštaja

1. Prvi red: `Scraper: RADI` / `NE RADI od <datum>` / `DELIMIČNO (<koje organizacije>)`.
2. Uzrok, jedna rečenica.
3. Dokaz: 2-4 konkretne vrednosti iz izlaza (HTTP kod, datumi, brojevi).
4. Predlog popravke, ili "ništa ne treba".

Nikad ne ispisuj ceo token ni lozinke; samo prvih 13 i poslednja 4 znaka.
