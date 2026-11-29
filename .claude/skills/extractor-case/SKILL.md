---
name: extractor-case
description: Pretvara konkretan Instagram post koji je pogrešno uvezen (pogrešan datum, vreme, cena, adresa, propušteno otkazivanje, duplikat, kviz koji fali) u reprodukciju i regresioni PHPUnit test, pa tek onda popravku DefaultExtractor-a. Koristi kad Maja pošalje short_code, link posta ili kaže "kviz X je pogrešan na sajtu". NE koristi kad scraper uopšte ne radi (to je scraper-health) ni za proveru mnogo postova odjednom (to je agent extractor-tester).
allowed-tools: Bash(ssh koznagde-ops db *), Bash(docker compose exec -T backend php artisan *), Bash(docker compose exec backend php artisan test*), Read, Grep, Glob, Edit, Write
---

# Extractor case: jedan loš post → test → popravka

Redosled je uvek isti. Popravka bez testa se ne prihvata, jer se ista greška inače vrati sa
sledećom izmenom prompta.

## 1. Nađi post (produkcija, samo čitanje)

Iz linka `instagram.com/p/<SHORT_CODE>/` uzmi short_code.
```bash
echo "SELECT ii.short_code, ii.posted_at, ii.status, ii.error_message, o.slug AS org, ii.caption, ii.extracted_data, ii.quiz_id FROM instagram_imports ii LEFT JOIN organizations o ON o.id = ii.organization_id WHERE ii.short_code = 'SHORT_CODE'" | ssh koznagde-ops db prod
```
Kviz na sajtu: `echo "SELECT slug, title, quiz_date, quiz_time, entry_fee, address, status FROM quizzes WHERE id = '<quiz_id>'" | ssh koznagde-ops db prod`.

## 2. Očekivano nasuprot dobijenom

Napravi tabelu `polje | u captionu piše | mi smo izvukli`. Dodaj jednu rečenicu o uzroku
(npr. „'subota 6.12.' protumačeno kao jun", „otkazivanje napisano kao 'ne radimo večeras'").

## 3. Reprodukuj lokalno (bez Apify-ja)

Sačuvaj caption u `storage/app/extractor-cases/<short_code>.txt` (lokalno, nije u gitu), pa:
```bash
docker compose exec -T backend php artisan quizzes:add-from-caption --org=<slug> --date=<posted_at Y-m-d> --dry < pub-quiz-api/storage/app/extractor-cases/<short_code>.txt
```
`--dry` ne upisuje ništa. Poziva Gemini (besplatna kvota), zato najviše par pokretanja.

## 4. Test koji pada

U `pub-quiz-api/tests/Feature/Extraction/` (napravi folder ako ne postoji), po uzoru na
`tests/Feature/ScraperLoggingTest.php`:
- caption ide kao fixture (`tests/fixtures/captions/<short_code>.txt`),
- **bez pravog LLM poziva**: testira se regex/fallback i post-processing u `DefaultExtractor`,
  a LLM odgovor se mockuje onim što je model stvarno vratio (iz `extracted_data`),
- tvrdnja je tačna vrednost polja koje je bilo pogrešno.

Pokreni test i potvrdi da **pada iz pravog razloga**.

## 5. Popravka

Najmanja izmena u `app/Services/Extraction/DefaultExtractor.php` (prompt ili post-processing).
Zatim ceo suite: `docker compose exec backend php artisan test`.
Posle izmene prompta predloži Maji da pokrene agenta **extractor-tester**, koji proverava da
ostale organizacije nisu pokvarene.

## 6. Izveštaj

```
Post: <short_code> (<organizacija>, <datum>)
Greška: <polje>: "<caption>" → <dobijeno> (očekivano <tačno>)
Uzrok: <jedna rečenica>
Test: tests/Feature/Extraction/<Ime>Test.php (pao pre, prolazi posle)
Popravka: <fajl:linija, šta>
Postojeći kviz na sajtu: <ostaje pogrešan dok se ne ispravi u adminu / reprocess>
```
Postojeći pogrešan kviz na produkciji ne menjaš. Predloži Maji izmenu kroz `/admin/kvizovi`.
