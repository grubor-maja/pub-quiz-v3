#!/usr/bin/env bash
#
# Writes the secrets kept in GitHub into a server .env file.
#
#   APIFY_TOKEN=... GEMINI_API_KEY=... bash scripts/server/env-upsert.sh pub-quiz-api/.env.prod
#
# Only the keys in MANAGED are touched, and only when GitHub actually sent a
# value: an empty or missing secret leaves the line as it was, so a secret
# that was never uploaded cannot blank out a working key. Every other line of
# the file stays exactly as it is.
#
# The file is rewritten in place (same inode). docker-compose mounts it as a
# single file, and a container keeps seeing the old one if it is replaced by
# a new file. Values are never printed; the output says only what changed.
set -euo pipefail
MANAGED="APIFY_TOKEN GEMINI_API_KEY SYNC_API_KEY MAIL_PASSWORD DISCORD_WEBHOOK_URL"
FILE="${1:?usage: env-upsert.sh <env file>}"
[ -f "$FILE" ] || { echo "env-upsert: $FILE ne postoji" >&2; exit 1; }

BACKUP_DIR="$HOME/backups/env"
mkdir -p "$BACKUP_DIR"; chmod 700 "$BACKUP_DIR"
cp -p "$FILE" "$BACKUP_DIR/$(basename "$FILE").$(date +%F-%H%M%S)"
# keep the last 10 copies per file
ls -1t "$BACKUP_DIR/$(basename "$FILE")".* 2>/dev/null | tail -n +11 | xargs -r rm -f

TMP=$(mktemp); trap 'rm -f "$TMP"' EXIT
cp "$FILE" "$TMP"
CHANGED=0
for k in $MANAGED; do
  v="${!k:-}"
  if [ -z "$v" ]; then echo "  $k: nema u GitHub-u, ne diram"; continue; fi
  old=$(grep -E "^$k=" "$TMP" | tail -n1 | cut -d= -f2- | tr -d '"\r' || true)
  if [ "$old" = "$v" ]; then echo "  $k: isto"; continue; fi
  # awk with the value in the environment, so no character in it is special
  K="$k" V="$v" awk 'BEGIN{k=ENVIRON["K"]; v=ENVIRON["V"]; done=0}
    index($0, k"=") == 1 { if (!done) { print k"="v; done=1 } ; next }
    { print }
    END { if (!done) print k"="v }' "$TMP" > "$TMP.new" && mv "$TMP.new" "$TMP"
  echo "  $k: PROMENJEN"; CHANGED=1
done

# In place: keeps the inode and the file's mode. Do not chmod 600 here, the
# web server inside the container reads this file as another user.
cat "$TMP" > "$FILE"
echo "env-upsert: gotovo (promena: $CHANGED)"
# exit 0 either way; the caller restarts containers regardless
