#!/bin/sh
# Osvezava spisak Cloudflare adresa za test i ops (Cloudflare ga retko menja).
# Na serveru: sh ~/pub-quiz-v3/nginx/update-cloudflare-ips.sh
set -e
tmp=$(mktemp)
{
  echo "# Samo Cloudflare sme do ovog sajta: bez ovoga se Cloudflare Access zaobilazi"
  echo "# direktnim zahtevom na IP servera. Spisak: https://www.cloudflare.com/ips"
  echo "# Osvezavanje: nginx/update-cloudflare-ips.sh"
  for ip in $(curl -fsS https://www.cloudflare.com/ips-v4) $(curl -fsS https://www.cloudflare.com/ips-v6); do
    echo "allow $ip;"
  done
  echo "allow 127.0.0.1;"
  echo "deny all;"
} > "$tmp"
grep -q '^allow 173\.245\.48\.0/20;' "$tmp" || { echo "Spisak izgleda prazno, ne menjam nista." >&2; exit 1; }
sudo cp "$tmp" /etc/nginx/cloudflare-only.inc
sudo restorecon /etc/nginx/cloudflare-only.inc 2>/dev/null || true
sudo nginx -t && sudo systemctl reload nginx
rm -f "$tmp"
echo "Cloudflare adrese osvezene."
