#!/usr/bin/env bash
# Server half of the deploy-check skill, run through claude-gate. Read-only.
# Usage (via gate): deploy-check [1h|24h]
SINCE="${1:-1h}"
set -u
echo; echo "--- Kontejneri ---"
docker ps -a --filter name=pubquiz --format '{{.Names}}' </dev/null | sort | while read -r c; do
  docker inspect -f '{{.Name}}|{{.State.Status}}|{{if .State.Health}}{{.State.Health.Status}}{{else}}-{{end}}|{{.RestartCount}}|{{.State.StartedAt}}' "$c" </dev/null
done | awk -F'|' '{ m=($2=="running" && $3!="unhealthy")?"OK":"!!"; sub("^/","",$1); printf "%s %-26s %-8s health=%-9s restarta=%s od %s\n", m, $1, $2, $3, $4, substr($5,1,16) }'

echo; echo "--- nginx na hostu ---"
echo "nginx: $(systemctl is-active nginx)"

echo; echo "--- HTTP statusi u logovima ($SINCE) ---"
for c in pubquiz-frontend pubquiz-backend pubquiz-staging-frontend pubquiz-staging-backend; do
  docker logs --since "$SINCE" "$c" 2>&1 </dev/null | awk -v c="$c" '
    match($0, /" [1-5][0-9][0-9] /) { s=substr($0, RSTART+2, 3); n[substr(s,1,1)"xx"]++; t++
      if (s ~ /^5/) { split($0, a, "\""); split(a[2], r, " "); e5[r[2]]++ } }
    END { printf "%-26s ukupno=%d 2xx=%d 3xx=%d 4xx=%d 5xx=%d\n", c, t, n["2xx"], n["3xx"], n["4xx"], n["5xx"]
          for (p in e5) printf "    5xx %4d  %s\n", e5[p], substr(p,1,90) }'
done

echo; echo "--- Najcesci 4xx na produkciji ($SINCE), bez skenera ---"
docker logs --since "$SINCE" pubquiz-backend 2>&1 </dev/null | awk '
  match($0, /" 4[0-9][0-9] /) { s=substr($0, RSTART+2, 3); split($0, a, "\""); split(a[2], r, " "); p=r[2]; sub(/\?.*/, "", p)
    if (p ~ /\.(env|php|git|bak|swp|old|sql|yml|ini|xml\.bak)|wp-|admin\.php|cgi-bin|phpmyadmin|eventmanager|Dockerfile/) next
    k[s" "p]++ }
  END { for (x in k) printf "%5d  %s\n", k[x], x }' | sort -rn | head -8

echo; echo "--- Laravel greske, produkcija ---"
docker exec pubquiz-backend sh -c '
  cd storage/logs 2>/dev/null || exit 0
  f=$(ls -t *.log 2>/dev/null | head -3)
  [ -z "$f" ] && { echo "(nema log fajlova)"; exit 0; }
  today=$(date -u +%Y-%m-%d); yday=$(date -u -d @$(( $(date +%s) - 86400 )) +%Y-%m-%d 2>/dev/null || echo x)
  echo "ERROR redova danas: $(cat $f | grep -c "^\[$today.*\.ERROR")  juce: $(cat $f | grep -c "^\[$yday.*\.ERROR")"
  cat $f | grep -E "^\[[0-9-]+ [0-9:]+\] [a-z]+\.(ERROR|CRITICAL|EMERGENCY)" | tail -n 6 | cut -c1-200' </dev/null

echo; echo "--- Server ---"
df -h / | awk 'NR==2 { m=($5+0>85)?"!!":"OK"; print m" disk: "$3" od "$2" ("$5")" }'
free -m | awk '/Mem:/ { printf "OK memorija: %d MB slobodno od %d MB\n", $7, $2 }'
echo "uptime:$(uptime | sed 's/.*up/ /; s/,  *[0-9]* user.*//')"

echo; echo "--- Kod na serveru ---"
for d in ~/pub-quiz-v3 ~/pub-quiz-v3-staging; do
  ( cd "$d" && echo "$(basename "$d"): $(git rev-parse --abbrev-ref HEAD) $(git log -1 --format='%h %cd %s' --date=format:'%d.%m. %H:%M' | cut -c1-90)" )
done
