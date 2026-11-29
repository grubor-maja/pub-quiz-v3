#!/usr/bin/env bash
# Stanje sajta posle deploya ili kad "nesto ne radi". Samo cita: nista ne
# restartuje, ne deployuje i ne menja.
#
#   bash .claude/skills/deploy-check/scripts/check.sh          # poslednjih 1h logova
#   bash .claude/skills/deploy-check/scripts/check.sh 24h      # duzi prozor
set -u
SINCE="${1:-1h}"
# Server: SSH alias koznagde-ops (kljuc samo za citanje, vidi scripts/server/claude-gate.sh).
IP=$(ssh -G koznagde-ops 2>/dev/null | awk '/^hostname /{print $2}')

echo "=== DEPLOY CHECK $(date -u '+%Y-%m-%d %H:%M UTC'), logovi: poslednjih $SINCE ==="

echo; echo "--- Spolja, kroz Cloudflare (ocekivano u zagradi) ---"
probe() { # url ocekivano
  local out; out=$(curl -s -o /dev/null -m 20 -w '%{http_code} %{time_total}s' "$1" 2>/dev/null || echo "000 -")
  local code=${out%% *}; local mark="OK"; [ "$code" != "$2" ] && mark="!!"
  printf '%s %-48s %s (%s)\n' "$mark" "$1" "$out" "$2"
}
probe https://koznagde.rs/ 200
probe https://koznagde.rs/api/quizzes 200
probe https://koznagde.rs/api/organizations 200
probe https://koznagde.rs/sitemap.xml 200
probe https://test.koznagde.rs/ 302
probe https://ops.koznagde.rs/ 302
N=$(curl -s -m 20 'https://koznagde.rs/api/quizzes' | python -c 'import sys,json
try:
  d=json.load(sys.stdin); print(d.get("total", "?"))
except Exception: print("?")' 2>/dev/null || echo "?")
echo "   /api/quizzes: $N nadolazecih kvizova (0 znaci da je sajt prazan, vidi scraper-health)"

echo; echo "--- Zaobilazenje Cloudflare-a direktno na IP (mora 403) ---"
for h in test ops; do
  c=$(curl -sk -o /dev/null -m 15 -w '%{http_code}' --resolve "$h.koznagde.rs:443:$IP" "https://$h.koznagde.rs/db/" 2>/dev/null || echo 000)
  m="OK"; [ "$c" != "403" ] && m="!!"
  echo "$m $h.koznagde.rs direktno: $c (403)"
done

ssh -o BatchMode=yes -o ConnectTimeout=15 koznagde-ops deploy-check "$SINCE"

echo; echo "--- Poslednji deployi (GitHub Actions) ---"
if command -v gh >/dev/null 2>&1; then
  for b in master dev; do
    gh run list --branch "$b" --limit 2 --json conclusion,status,displayTitle,createdAt \
      --jq ".[] | \"$b: \(.conclusion // .status) \(.createdAt[0:16]) \(.displayTitle[0:70])\"" 2>/dev/null || echo "$b: (gh nije dostupan)"
  done
else
  echo "(gh CLI nije instaliran)"
fi
