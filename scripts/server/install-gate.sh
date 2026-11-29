#!/usr/bin/env bash
#
# One-time setup of Claude's read-only access and the server watchdog.
# Run from the repo root on Maja's machine, with the existing deploy key:
#
#   bash scripts/server/install-gate.sh
#
# What it does on the server (all idempotent, safe to run again to update):
#   1. copies claude-gate and its read-only scripts to ~/claude-gate
#   2. adds Claude's public key (~/.ssh/claude_ops.pub) to authorized_keys,
#      locked to claude-gate with no shell, no tty and no forwarding
#   3. installs cron: server-watch every 15 min
set -euo pipefail
HOST="${SERVER:-koznagde-deploy}"   # SSH alias iz ~/.ssh/config, postojeci deploy kljuc
PUB="$HOME/.ssh/claude_ops.pub"
[ -f "$PUB" ] || { echo "nema $PUB; napravi: ssh-keygen -t ed25519 -N '' -C claude_ops -f ~/.ssh/claude_ops" >&2; exit 1; }

SSH=(ssh -o BatchMode=yes -o ConnectTimeout=15 "$HOST")

echo "1/3 kopiram skripte u ~/claude-gate"
"${SSH[@]}" 'mkdir -p ~/claude-gate/remote && chmod 700 ~/claude-gate'
tar -C scripts/server -cf - claude-gate.sh notify-discord.sh server-watch.sh remote \
  | "${SSH[@]}" 'tar -C ~/claude-gate -xf - && chmod 700 ~/claude-gate/*.sh ~/claude-gate/remote/*.sh'

echo "2/3 kljuc za Claude-a (samo claude-gate)"
LINE="command=\"bash ~/claude-gate/claude-gate.sh\",no-pty,no-port-forwarding,no-agent-forwarding,no-X11-forwarding,no-user-rc $(cat "$PUB")"
printf '%s\n' "$LINE" | "${SSH[@]}" '
  f=~/.ssh/authorized_keys; read -r line
  grep -v "claude_ops\$" "$f" > "$f.new" || true
  printf "%s\n" "$line" >> "$f.new"
  chmod 600 "$f.new" && mv "$f.new" "$f"
  command -v restorecon >/dev/null && restorecon "$f" || true
  echo "   authorized_keys: $(grep -c claude_ops "$f") claude_ops red"'

echo "3/3 cron: server-watch na 15 min"
"${SSH[@]}" '
  ( crontab -l 2>/dev/null | grep -v "claude-gate/server-watch.sh" ; \
    echo "*/15 * * * * bash \$HOME/claude-gate/server-watch.sh >> \$HOME/claude-gate/watch.log 2>&1" ) | crontab -
  crontab -l | grep -c server-watch | sed "s/^/   cron redova: /"'

echo "Gotovo. Provera: ssh koznagde-ops help"
