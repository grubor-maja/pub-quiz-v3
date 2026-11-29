#!/usr/bin/env bash
#
# What the backend is configured with, without showing a single secret.
# Run through claude-gate with ENVNAME, DIR, ENVFILE, APP exported.
#
#  - ordinary keys (APP_URL, MAIL_MAILER, ...) are printed as they are
#  - secret-looking keys (KEY, TOKEN, SECRET, PASSWORD, WEBHOOK, ...) only as
#    "set, N chars, sha256:abcd1234" so two values can be compared
#  - the file the container really reads is compared with the one on disk:
#    a single-file bind mount keeps the old file if it was replaced rather
#    than rewritten, which is how "token in file != token in container" happens
set -u

is_secret() { [[ "$1" =~ (KEY|TOKEN|SECRET|PASSWORD|PASS|WEBHOOK|DSN|PRIVATE|CREDENTIAL) ]]; }
fp() { printf '%s' "$1" | sha256sum | cut -c1-8; }

show() { # file label
  local f="$1"
  if [ ! -f "$f" ]; then echo "  (nema fajla $f)"; return; fi
  echo "  menjano: $(date -u -r "$f" '+%Y-%m-%d %H:%M UTC'), prava: $(stat -c '%a' "$f")"
  grep -vE '^[[:space:]]*(#|$)' "$f" | while IFS= read -r line; do
    k="${line%%=*}"; v="${line#*=}"; v="${v%$'\r'}"; v="${v#\"}"; v="${v%\"}"
    if is_secret "$k"; then
      if [ -z "$v" ]; then printf '  %-28s PRAZNO\n' "$k"
      else printf '  %-28s set, %d znakova, sha256:%s\n' "$k" "${#v}" "$(fp "$v")"; fi
    else
      printf '  %-28s %s\n' "$k" "$v"
    fi
  done
}

echo "=== ENV INSPECT ($ENVNAME) $(date -u '+%Y-%m-%d %H:%M UTC') ==="
echo; echo "--- $ENVFILE (backend) ---"
show "$ENVFILE"
echo; echo "--- $DIR/.env (docker compose: baza) ---"
show "$DIR/.env"

echo; echo "--- Da li kontejner vidi isti fajl ---"
for c in $APP ${SCHED:-}; do
  [ -z "$c" ] && continue
  host=$(sha256sum "$ENVFILE" 2>/dev/null | cut -c1-12)
  inside=$(docker exec "$c" sh -c 'sha256sum /var/www/html/.env 2>/dev/null' </dev/null | cut -c1-12)
  started=$(docker inspect -f '{{.State.StartedAt}}' "$c" 2>/dev/null </dev/null | cut -c1-16)
  if [ -z "$inside" ]; then echo "!! $c: ne mogu da procitam .env u kontejneru"
  elif [ "$host" = "$inside" ]; then echo "OK $c: isti .env (pokrenut $started)"
  else echo "!! $c: kontejner vidi STARI .env (pokrenut $started). Treba: apply-secrets ili recreate."; fi
done

echo; echo "--- Laravel config cache ---"
docker exec "$APP" sh -c 'test -f bootstrap/cache/config.php && echo "config je kesiran (izmene .env traze restart kontejnera)" || echo "config nije kesiran"' </dev/null
