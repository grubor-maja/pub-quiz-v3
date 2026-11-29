#!/usr/bin/env bash
#
# claude-gate: the only thing Claude's SSH key can run on the server.
#
# ~/.ssh/authorized_keys has
#   command="bash ~/claude-gate/claude-gate.sh",no-pty,no-port-forwarding,no-agent-forwarding,no-X11-forwarding ssh-ed25519 AAAA... claude_ops
# so whatever Claude asks for arrives in $SSH_ORIGINAL_COMMAND and is matched
# against the list below. Nothing is passed to a shell, every command only
# reads, and all output goes through redact() so secret values never leave.
#
# Installed by scripts/server/install-gate.sh into ~/claude-gate (not the git
# checkout), so a push to dev cannot widen what the key may do.
#
#   ssh koznagde-ops help
set -u
umask 077
GATE_DIR="$HOME/claude-gate"
LOG="$GATE_DIR/gate.log"
CMD="${SSH_ORIGINAL_COMMAND:-help}"
printf '%s %s\n' "$(date -u +%FT%TZ)" "$(printf '%s' "$CMD" | tr -cd '[:print:]' | cut -c1-300)" >> "$LOG"

# Split on whitespace only. No eval, no globbing.
set -f
read -r -a ARGS <<< "$CMD"
set +f
SUB="${ARGS[0]:-help}"

die() { echo "claude-gate: $*" >&2; exit 126; }

# prod|test -> directory, env file, containers
pick_env() {
  case "${1:-prod}" in
    prod|production) ENVNAME=prod; DIR="$HOME/pub-quiz-v3"; ENVFILE="$DIR/pub-quiz-api/.env.prod"; DB=pubquiz-mysql; APP=pubquiz-backend; SCHED=pubquiz-scheduler ;;
    test|staging) ENVNAME=test; DIR="$HOME/pub-quiz-v3-staging"; ENVFILE="$DIR/pub-quiz-api/.env.staging"; DB=pubquiz-staging-mysql; APP=pubquiz-staging-backend; SCHED="" ;;
    *) die "okruzenje mora biti prod ili test" ;;
  esac
  export ENVNAME DIR ENVFILE DB APP SCHED
}

# Every secret-looking value from every env file on the box, replaced with
# ***KEY*** wherever it shows up in the output.
redact() {
  awk -v files="$HOME/pub-quiz-v3/pub-quiz-api/.env.prod $HOME/pub-quiz-v3/.env $HOME/pub-quiz-v3-staging/pub-quiz-api/.env.staging $HOME/pub-quiz-v3-staging/.env $HOME/pub-quiz-ops/credentials.txt" '
    BEGIN {
      n = split(files, f, " ")
      for (i = 1; i <= n; i++) {
        while ((getline line < f[i]) > 0) {
          if (line ~ /^[[:space:]]*#/ || index(line, "=") == 0) continue
          k = substr(line, 1, index(line, "=") - 1); v = substr(line, index(line, "=") + 1)
          gsub(/^["'\'']|["'\'']$/, "", v); gsub(/\r/, "", v)
          if (k ~ /(KEY|TOKEN|SECRET|PASSWORD|PASS|WEBHOOK|DSN|PRIVATE|CREDENTIAL)/ && length(v) >= 6) { s[v] = k }
        }
        close(f[i])
      }
    }
    {
      for (v in s) { while ((p = index($0, v)) > 0) $0 = substr($0, 1, p - 1) "***" s[v] "***" substr($0, p + length(v)) }
      print
    }'
}

run() { "$@" 2>&1 | redact; exit "${PIPESTATUS[0]}"; }

case "$SUB" in
  help)
    cat <<'EOF'
claude-gate komande (sve samo citaju):
  deploy-check [1h|24h]            kontejneri, nginx, HTTP statusi, Laravel greske, disk, commit
  scraper-health [prod|test]       Apify token (maskiran), syncovi, kvizovi po organizaciji
  scraper-status [prod|test]       php artisan scraper:status
  quizzes-audit [prod|test]        php artisan quizzes:audit --json
  env-inspect [prod|test]          kljucevi iz .env, tajne samo kao otisak
  logs <kontejner> [1h]            docker logs (pubquiz-*), poslednjih 400 redova
  laravel-log [prod|test] [N]      poslednjih N redova laravel.log (max 400)
  db [prod|test]                   jedan SELECT sa stdin-a (bez tabela sa korisnicima)
EOF
    ;;
  deploy-check)
    since="${ARGS[1]:-1h}"; [[ "$since" =~ ^[0-9]{1,3}[mhd]$ ]] || die "prozor mora biti npr. 1h ili 24h"
    run bash "$GATE_DIR/remote/deploy-check.sh" "$since" ;;
  scraper-health)
    pick_env "${ARGS[1]:-prod}"; run bash "$GATE_DIR/remote/scraper-health.sh" ;;
  scraper-status)
    pick_env "${ARGS[1]:-prod}"; run docker exec "$APP" php artisan scraper:status --runs=10 --calls=30 ;;
  quizzes-audit)
    pick_env "${ARGS[1]:-prod}"; run docker exec "$APP" php artisan quizzes:audit --json ;;
  env-inspect)
    pick_env "${ARGS[1]:-prod}"; run bash "$GATE_DIR/remote/env-inspect.sh" ;;
  logs)
    c="${ARGS[1]:-}"; since="${ARGS[2]:-1h}"
    [[ "$c" =~ ^pubquiz-[a-z-]{2,40}$ ]] || die "kontejner mora biti pubquiz-..."
    [[ "$since" =~ ^[0-9]{1,3}[mhd]$ ]] || die "prozor mora biti npr. 1h"
    run docker logs --since "$since" --tail 400 "$c" ;;
  laravel-log)
    pick_env "${ARGS[1]:-prod}"; n="${ARGS[2]:-100}"; [[ "$n" =~ ^[0-9]{1,3}$ ]] || die "N mora biti broj"
    run docker exec "$APP" sh -c "tail -n $n storage/logs/laravel.log 2>/dev/null || echo '(nema laravel.log)'" ;;
  db)
    pick_env "${ARGS[1]:-prod}"
    sql="$(head -c 4000 | tr '\n\r' '  ' | sed 's/[[:space:]]*;*[[:space:]]*$//')"
    lower="$(printf '%s' "$sql" | tr '[:upper:]' '[:lower:]')"
    [[ "$lower" =~ ^[[:space:]]*(select|show|describe|desc|explain|with)[[:space:]] ]] || die "dozvoljen je samo SELECT/SHOW/DESCRIBE/EXPLAIN"
    [[ "$lower" == *";"* ]] && die "samo jedan upit, bez ;"
    [[ "$lower" =~ (into[[:space:]]+(outfile|dumpfile)|load_file|sleep\(|benchmark\() ]] && die "zabranjena funkcija"
    [[ "$lower" =~ (users|password|sessions|personal_access_tokens|favorites|subscriptions|audit_logs) ]] && die "tabele sa licnim podacima nisu dozvoljene"
    printf 'START TRANSACTION READ ONLY; %s; ROLLBACK;\n' "$sql" \
      | docker exec -i "$DB" sh -c 'exec mysql --default-character-set=utf8mb4 --table -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" 2>&1' \
      | head -n 300 | redact ;;
  *)
    die "komanda nije dozvoljena: $SUB (ssh koznagde-ops help)" ;;
esac
