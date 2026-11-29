#!/usr/bin/env bash
#
# One Discord message. Used by GitHub Actions and by cron on the server.
#
#   notify-discord.sh <error|warning|ok|info> "<naslov>" "<tekst>" [link]
#
# The webhook comes from $DISCORD_WEBHOOK_URL, or on the server from the
# production .env. No webhook means no message, never a failure: an alert
# must not be the thing that breaks a deploy.
set -u
LEVEL="${1:-info}"; TITLE="${2:-}"; BODY="${3:-}"; LINK="${4:-}"

URL="${DISCORD_WEBHOOK_URL:-}"
if [ -z "$URL" ] && [ -f "$HOME/pub-quiz-v3/pub-quiz-api/.env.prod" ]; then
  URL=$(grep -E '^DISCORD_WEBHOOK_URL=' "$HOME/pub-quiz-v3/pub-quiz-api/.env.prod" | cut -d= -f2- | tr -d '"\r ')
fi
[ -z "$URL" ] && { echo "notify-discord: nema DISCORD_WEBHOOK_URL, preskacem"; exit 0; }

case "$LEVEL" in
  error)   EMOJI="🔴"; COLOR=15548997 ;;
  warning) EMOJI="🟡"; COLOR=16705372 ;;
  ok)      EMOJI="🟢"; COLOR=5763719 ;;
  *)       EMOJI="🔵"; COLOR=3447003 ;;
esac

PAYLOAD=$(jq -n --arg t "$EMOJI $TITLE" --arg d "${BODY:0:3500}" --arg u "$LINK" --argjson c "$COLOR" \
  '{username: "koznagde", embeds: [{title: ($t[0:250]), description: $d, color: $c} + (if $u == "" then {} else {url: $u} end)]}')

code=$(curl -s -o /dev/null -w '%{http_code}' -m 15 -H 'Content-Type: application/json' -d "$PAYLOAD" "$URL" || echo 000)
echo "notify-discord: $code"
exit 0
