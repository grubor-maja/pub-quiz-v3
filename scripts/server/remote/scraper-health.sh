#!/usr/bin/env bash
# Server half of the scraper-health skill, run through claude-gate with
# ENVNAME, DIR, ENVFILE, DB, APP, SCHED exported. Read-only, spends no Apify credit.
set -u
cd "$DIR"
q() { docker exec -i "$DB" sh -c 'exec mysql --default-character-set=utf8mb4 -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" --table 2>/dev/null'; }

echo "=== SCRAPER HEALTH ($ENVNAME) $(date -u '+%Y-%m-%d %H:%M UTC') ==="

echo; echo "--- Apify nalog (bez troska kredita) ---"
T=$(grep -E "^APIFY_TOKEN=" "$ENVFILE" | cut -d= -f2- | tr -d '"\r ')
if [ -z "$T" ]; then
  echo "APIFY_TOKEN: NEMA ga u $ENVFILE"
else
  echo "APIFY_TOKEN u $ENVFILE: ${T:0:13}...${T: -4}"
  CODE=$(curl -s -o /dev/null -w '%{http_code}' -H "Authorization: Bearer $T" https://api.apify.com/v2/users/me)
  echo "users/me HTTP: $CODE  (200 ok, 401 = los token)"
  if [ "$CODE" = "200" ]; then
    curl -s -H "Authorization: Bearer $T" https://api.apify.com/v2/users/me/limits \
      | jq -r '.data | "Potroseno ovog ciklusa: $\(.current.monthlyUsageUsd // 0 | . * 100 | round / 100) od $\(.limits.maxMonthlyUsageUsd)  (ciklus \(.monthlyUsageCycle.startAt[0:10]) - \(.monthlyUsageCycle.endAt[0:10]))"'
  fi
  # Token koji kontejner stvarno koristi; razlikuje se od fajla dok se kontejner ne restartuje.
  CT=$(docker exec "$APP" printenv APIFY_TOKEN 2>/dev/null </dev/null || true)
  if [ -n "$CT" ] && [ "$CT" != "$T" ]; then
    echo "UPOZORENJE: kontejner $APP koristi DRUGI token (${CT:0:13}...${CT: -4}) nego $ENVFILE. Treba restart."
  fi
fi

echo; echo "--- Kontejneri ---"
for c in $APP $SCHED; do
  [ -n "$c" ] && docker inspect -f "$c: {{.State.Status}}, pokrenut {{.State.StartedAt}}" "$c" 2>/dev/null </dev/null
done
[ -z "$SCHED" ] && echo "(test nema scheduler: sync se pokrece rucno)"

echo; echo "--- Poslednji syncovi (sync_runs) ---"
q <<'SQL' || echo "(tabela sync_runs jos ne postoji na ovom okruzenju)"
SELECT started_at, `trigger`, status, orgs_ok, orgs_failed, posts_fetched, quizzes_created, quizzes_updated, LEFT(error_summary,80) AS greska
FROM sync_runs ORDER BY started_at DESC LIMIT 7;
SQL

echo; echo "--- Apify pozivi, poslednjih 7 dana, po ishodu (apify_calls) ---"
q <<'SQL' || echo "(tabela apify_calls jos ne postoji na ovom okruzenju)"
SELECT DATE(created_at) AS dan, outcome, COUNT(*) AS poziva, SUM(items_returned) AS stiglo, MAX(http_status) AS http
FROM apify_calls WHERE created_at > NOW() - INTERVAL 7 DAY GROUP BY dan, outcome ORDER BY dan DESC, outcome;
SQL

echo; echo "--- Po organizaciji ---"
q <<'SQL'
SELECT o.name AS organizacija,
  (SELECT MAX(ii.created_at) FROM instagram_imports ii WHERE ii.organization_id=o.id) AS poslednji_uvoz,
  (SELECT COUNT(*) FROM instagram_imports ii WHERE ii.organization_id=o.id AND ii.created_at > NOW() - INTERVAL 7 DAY) AS postova_7d,
  (SELECT COUNT(*) FROM quizzes q WHERE q.organization_id=o.id AND q.created_at > NOW() - INTERVAL 7 DAY) AS novih_kvizova_7d,
  (SELECT COUNT(*) FROM quizzes q WHERE q.organization_id=o.id AND q.status='published' AND q.quiz_date >= CURDATE()) AS nadolazecih,
  (SELECT COUNT(*) FROM quizzes q WHERE q.organization_id=o.id AND q.status='published' AND q.quiz_date >= CURDATE() AND (q.description IS NULL OR q.description='')) AS nadol_bez_opisa
FROM organizations o ORDER BY o.name;
SQL

echo; echo "--- Ukupno na sajtu ---"
q <<'SQL'
SELECT COUNT(*) AS nadolazecih_kvizova, MIN(quiz_date) AS prvi, MAX(quiz_date) AS poslednji
FROM quizzes WHERE status='published' AND quiz_date >= CURDATE();
SQL

echo; echo "--- Neobradjeni / neuspeli uvozi ---"
q <<'SQL'
SELECT status, COUNT(*) AS broj, MIN(created_at) AS najstariji FROM instagram_imports WHERE status IN ('pending','failed') GROUP BY status;
SQL

echo; echo "--- Poslednje greske scrapera u logu ---"
docker exec "$APP" sh -c 'cd storage/logs 2>/dev/null && ls -t scraper-*.log laravel*.log 2>/dev/null | head -3 | xargs -r grep -hE "ERROR|WARNING" 2>/dev/null | grep -iE "apify|instagram|sync|extract" | tail -n 8 | cut -c1-220' </dev/null \
  || echo "(log nije dostupan)"
