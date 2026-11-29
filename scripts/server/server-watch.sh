#!/usr/bin/env bash
#
# Cron on the server, every 15 minutes. Sends a Discord message when something
# goes wrong and again when it is fixed, never twice for the same problem.
#
#   */15 * * * * bash $HOME/claude-gate/server-watch.sh >> $HOME/claude-gate/watch.log 2>&1
#
# Checks: disk, containers down or restarting, and the nightly DB backup.
# GitHub Actions (health.yml) watches the site from outside; this covers what
# can only be seen from inside the box.
set -u
STATE="$HOME/claude-gate/watch.state"
NOTIFY="bash $HOME/claude-gate/notify-discord.sh"
touch "$STATE"

declare -A NOW=()     # key -> message, for every problem seen in this run

disk=$(df -P / | awk 'NR==2 { print $5+0 }')
[ "$disk" -ge 85 ] && NOW[disk]="Disk je ${disk}% pun. Predlog: docker image prune -af (posle deploya)."

for c in pubquiz-mysql pubquiz-backend pubquiz-frontend pubquiz-scheduler pubquiz-staging-mysql pubquiz-staging-backend pubquiz-staging-frontend; do
  st=$(docker inspect -f '{{.State.Status}} {{.RestartCount}}' "$c" 2>/dev/null </dev/null || echo "missing 0")
  status=${st% *}; restarts=${st#* }
  [ "$status" != "running" ] && NOW["down:$c"]="Kontejner $c je $status."
  prev=$(grep -E "^restarts:$c=" "$STATE.counts" 2>/dev/null | cut -d= -f2)
  if [ -n "$prev" ] && [ "$restarts" -gt "$prev" ]; then
    NOW["restart:$c"]="Kontejner $c se restartovao (ukupno $restarts). Logovi: ops.koznagde.rs/logs/"
  fi
  echo "restarts:$c=$restarts"
done > "$STATE.counts.new"
mv "$STATE.counts.new" "$STATE.counts"

latest=$(ls -1t "$HOME"/backups/pubquiz-*.sql.gz 2>/dev/null | head -n1)
if [ -z "$latest" ]; then
  NOW[backup]="Nema nijednog backupa baze u ~/backups."
else
  age_h=$(( ( $(date +%s) - $(stat -c %Y "$latest") ) / 3600 ))
  [ "$age_h" -gt 26 ] && NOW[backup]="Poslednji backup baze je star ${age_h}h ($(basename "$latest")). Cron backup verovatno ne radi."
fi

# New problems -> error message. Problems that went away -> ok message.
for k in "${!NOW[@]}"; do
  grep -qxF "$k" "$STATE" || { $NOTIFY error "PROD server: problem" "${NOW[$k]}"; echo "$k" >> "$STATE"; }
done
while IFS= read -r k; do
  [ -z "$k" ] && continue
  if [ -z "${NOW[$k]+x}" ]; then
    case "$k" in restart:*) ;; *) $NOTIFY ok "PROD server: reseno" "Vise nije problem: $k" ;; esac
    sed -i "\#^$k\$#d" "$STATE"
  fi
done < <(cat "$STATE")
